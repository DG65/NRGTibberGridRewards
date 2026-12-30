<?php

declare(strict_types=1);

/**
 * Lesende Prüffunktion für die Speicherdaten bei Tibber (seit 2.17.0).
 *
 * Fragt über die inoffizielle App-API ab, was Tibber zu einem bei Grid Rewards angemeldeten Speicher weiß:
 * Fahrplan (Laden/Entladen/Ladestand je Viertelstunde), Aktivitäten, Ertrag und Prämien je Tag. Reine
 * Abfragen, keine Änderung. Die Feldnamen stammen aus dem Quellcode von
 * JohNan/homeassistant-tibber_grid_rewards und können sich jederzeit ändern - deshalb vier getrennte
 * Anfragen (eine abgelehnte darf die anderen nicht mitreißen) und keine Deutung unbekannter Einheiten.
 *
 * Kein Vertrag: Die Rückgaben sind zur Fehlersuche gedacht und dürfen sich ändern.
 */
trait TibberBatteryProbe
{
    /**
     * Fragt die Speicherdaten ab, merkt sich die Rohantworten und gibt eine Zusammenfassung zurück.
     * Nur aus der Konsole bzw. über die Schaltfläche sinnvoll (vier Netzabfragen).
     */
    public function ProbeBatteryData(): string
    {
        if ($this->ActiveProvider() !== 'tibber') {
            return $this->Translate('ℹ️ Battery data is only available with Tibber.');
        }
        if ($this->ReadPropertyStringSafe('Email') === '' || $this->GetPasswordSecret() === '') {
            return $this->Translate('⚠️ No credentials (email/password) entered.');
        }
        $homeId = $this->ReadPropertyStringSafe('Home_ID');
        if ($homeId === '' || $homeId === '0') {
            return $this->Translate('No Grid Rewards home selected (Home_ID).');
        }
        $batteries = $this->KnownBatteries();
        if (count($batteries) === 0) {
            return $this->Translate('ℹ️ Tibber reports no battery for Grid Rewards on this home.');
        }
        if (!$this->EnsureToken()) {
            return $this->Translate('❌ Login failed - check email/password.');
        }

        $now = time();
        $utc = static function (int $ts): string {
            return gmdate('Y-m-d\TH:i:s\Z', $ts);
        };
        $today = strtotime('today', $now);
        $monthStart = strtotime(date('Y-m-01 00:00:00', $now));
        $rewards = $this->ProbeQuery(
            'query($homeId: String!, $from: String!, $to: String!) { me { home(id: $homeId) {'
            . ' gridRewardsHistoryPeriod(from: $from, to: $to, resolution: monthly) {'
            . ' from to currency chart { items { from to batteryRewards vehicleRewards totalReward } } } } } }',
            ['homeId' => $homeId, 'from' => $utc($monthStart), 'to' => $utc(strtotime('+1 month', $monthStart))],
            'gridRewardsHistoryPeriod'
        );

        $result = ['probedAt' => $now, 'batteries' => [], 'rewards' => $rewards];
        foreach ($batteries as $b) {
            $ids = ['homeId' => $homeId, 'deviceId' => $b['batteryId']];
            $b['timeline'] = $this->ProbeQuery(
                'query($homeId: String!, $deviceId: String!, $from: DateTime!, $to: DateTime!, $resolution: BatteryTimelineResolution!) {'
                . ' me { home(id: $homeId) { batteryTimeline(id: $deviceId, from: $from, to: $to, resolution: $resolution) {'
                . ' energyFlow { items { kind time charged discharged } }'
                . ' stateOfCharge { items { kind time stateOfCharge } } } } } }',
                $ids + ['from' => $utc($today), 'to' => $utc(strtotime('+2 days', $today) - 1), 'resolution' => 'QUARTER_HOURLY'],
                'batteryTimeline'
            );
            $b['activity'] = $this->ProbeQuery(
                'query($homeId: String!, $deviceId: String!, $from: DateTime!, $to: DateTime!) {'
                . ' me { home(id: $homeId) { batteryActivityHistory(id: $deviceId, from: $from, to: $to) {'
                . ' items { from to reason { __typename } secondaryReason { __typename } } } } } }',
                $ids + ['from' => $utc($now - 86400), 'to' => $utc($now + 3600)],
                'batteryActivityHistory'
            );
            $b['value'] = $this->ProbeQuery(
                'query($homeId: String!, $deviceId: String!) { me { home(id: $homeId) { battery(id: $deviceId) {'
                . ' aggregatedHistory { periods { key batteryValueItems { value unit kind } } } } } } }',
                $ids,
                'battery'
            );
            $result['batteries'][] = $b;
        }

        $this->WriteAttributeString('BatteryProbe', (string) json_encode($result));
        return $this->FormatBatteryProbe($result);
    }

    /** Rohantworten der letzten Prüfung als JSON ('{}' = noch keine). Ohne Netzabfrage. */
    public function GetBatteryProbe(): string
    {
        $raw = $this->ReadAttributeStringSafe('BatteryProbe');
        return $raw !== '' ? $raw : '{}';
    }

    /** Speicher aus dem letzten echten Grid-Rewards-Status: [['name', 'make', 'batteryId'], …]. */
    private function KnownBatteries(): array
    {
        $status = json_decode($this->ReadAttributeStringSafe('LastRealStatus'), true);
        $out = [];
        foreach ((array) ($status['flexDevices'] ?? []) as $d) {
            if (is_array($d) && ($d['__typename'] ?? '') === 'GridRewardBattery' && (string) ($d['batteryId'] ?? '') !== '') {
                $out[] = [
                    'name'      => (string) ($d['shortName'] ?? ($d['make'] ?? '?')),
                    'make'      => (string) ($d['make'] ?? ''),
                    'batteryId' => (string) $d['batteryId'],
                ];
            }
        }
        return $out;
    }

    /**
     * Eine Abfrage gegen die App-API. Liefert die Daten unter me.home.<Feld> oder Tibbers Fehlertext.
     *
     * @return array{ok:bool,error:string,data:mixed}
     */
    private function ProbeQuery(string $query, array $variables, string $field): array
    {
        $r = $this->ProviderHttp('POST', self::GQL_URL, [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $this->ReadAttributeStringSafe('JWT'),
        ], (string) json_encode(['query' => $query, 'variables' => $variables]));
        if ($r['status'] === 0) {
            return ['ok' => false, 'error' => $r['error'], 'data' => null];
        }
        $json = json_decode($r['body'], true);
        $messages = [];
        foreach ((array) ($json['errors'] ?? []) as $e) {
            $messages[] = substr((string) ($e['message'] ?? '?'), 0, 200);
        }
        $data = $json['data']['me']['home'][$field] ?? null;
        if ($messages) {
            return ['ok' => false, 'error' => implode(' | ', $messages), 'data' => $data];
        }
        if ($r['status'] >= 400 || !is_array($json)) {
            return ['ok' => false, 'error' => 'HTTP ' . $r['status'], 'data' => null];
        }
        return ['ok' => true, 'error' => '', 'data' => $data];
    }

    /** Lesbare Zusammenfassung. Lade-/Entladewerte werden nur gezählt: ihre Einheit ist nicht bekannt. */
    private function FormatBatteryProbe(array $result): string
    {
        $time = static function ($iso): string {
            $ts = strtotime((string) $iso);
            return $ts === false ? '?' : date('d.m. H:i', $ts);
        };
        $fail = function (string $label, array $q): ?string {
            if (!$q['ok']) {
                return $label . ': ' . sprintf($this->Translate('Tibber reports an error: %s'), $q['error']);
            }
            return null;
        };
        $lines = [];
        foreach ($result['batteries'] as $b) {
            $lines[] = '🔋 ' . $b['name'] . ($b['make'] !== '' ? ' (' . $b['make'] . ')' : '');

            $label = $this->Translate('Schedule');
            $flow = (array) ($b['timeline']['data']['energyFlow']['items'] ?? []);
            $soc = (array) ($b['timeline']['data']['stateOfCharge']['items'] ?? []);
            if (($error = $fail($label, $b['timeline'])) !== null) {
                $lines[] = $error;
            } elseif (!$flow && !$soc) {
                $lines[] = $label . ': ' . $this->Translate('no data');
            } else {
                $charging = 0;
                $discharging = 0;
                foreach ($flow as $i) {
                    $charging += ((float) ($i['charged'] ?? 0)) > 0 ? 1 : 0;
                    $discharging += ((float) ($i['discharged'] ?? 0)) > 0 ? 1 : 0;
                }
                $all = $flow ?: $soc;
                $lines[] = $label . ': ' . sprintf($this->Translate('%d intervals from %s to %s, charging in %d, discharging in %d'),
                    count($all), $time($all[0]['time'] ?? ''), $time($all[count($all) - 1]['time'] ?? ''), $charging, $discharging);
                $values = [];
                foreach ($soc as $i) {
                    if (isset($i['stateOfCharge'])) {
                        $values[] = (float) $i['stateOfCharge'];
                    }
                }
                if ($values) {
                    $lines[] = '   ' . sprintf($this->Translate('State of charge: %s to %s %%'), (string) min($values), (string) max($values));
                }
            }

            $label = $this->Translate('Activities (last 24 hours)');
            $items = (array) ($b['activity']['data']['items'] ?? []);
            if (($error = $fail($label, $b['activity'])) !== null) {
                $lines[] = $error;
            } elseif (!$items) {
                $lines[] = $label . ': ' . $this->Translate('no data');
            } else {
                $lines[] = $label . ': ' . count($items);
                foreach (array_slice($items, -5) as $i) {
                    $lines[] = '   ' . $time($i['from'] ?? '') . ' – ' . $time($i['to'] ?? '') . '  ' . $this->BatteryReasonText((string) ($i['reason']['__typename'] ?? '?'));
                }
            }

            $label = $this->Translate('Earnings');
            $periods = (array) ($b['value']['data']['aggregatedHistory']['periods'] ?? []);
            if (($error = $fail($label, $b['value'])) !== null) {
                $lines[] = $error;
            } elseif (!$periods) {
                $lines[] = $label . ': ' . $this->Translate('no data');
            } else {
                $lines[] = $label . ':';
                foreach ($periods as $p) {
                    $lines[] = '   ' . $this->BatteryPeriodText((string) ($p['key'] ?? '?')) . ': '
                        . $this->BatteryValueText((array) ($p['batteryValueItems'] ?? []));
                }
            }
            $lines[] = '';
        }

        $label = $this->Translate('Battery rewards per day (this month)');
        $r = $result['rewards'];
        if (($error = $fail($label, $r)) !== null) {
            $lines[] = $error;
            return implode("\n", $lines);
        }
        $days = [];
        foreach ((array) ($r['data']['chart']['items'] ?? []) as $i) {
            if (isset($i['batteryRewards'])) {
                $ts = strtotime((string) ($i['from'] ?? ''));
                $days[] = '   ' . ($ts === false ? '?' : date('d.m.', $ts)) . ': '
                    . $this->BatteryMoney($i['batteryRewards'], (string) ($r['data']['currency'] ?? ''));
            }
        }
        $lines[] = $label . ($days ? ':' : ': ' . $this->Translate('no data'));
        return implode("\n", array_merge($lines, array_slice($days, -7)));
    }

    /** Tibbers Grund (GraphQL-Typname) in Worten; unbekannte Namen bleiben, wie Tibber sie liefert. */
    private function BatteryReasonText(string $type): string
    {
        $texts = [
            'NoActiveSchedule'             => $this->Translate('No active schedule'),
            'ChargingAtLowPrice'           => $this->Translate('Charging at a low price'),
            'ChargingWithSolarProduction'  => $this->Translate('Charging with solar power'),
            'DischargingAtHighPrice'       => $this->Translate('Discharging at a high price'),
            'DischargingWithUpcomingSolar' => $this->Translate('Discharging, solar power expected'),
            'IdleWithUpcomingSolar'        => $this->Translate('Idle, solar power expected'),
            'IdleWithUpcomingLowPrice'     => $this->Translate('Idle, low price expected'),
            'IdleWithUpcomingHighPrice'    => $this->Translate('Idle, high price expected'),
            'IdlePowerTariff'              => $this->Translate('Idle because of the power tariff'),
            'IdleUpcomingPowerTariff'      => $this->Translate('Idle, power tariff coming up'),
            'DischargingPowerTariff'       => $this->Translate('Discharging because of the power tariff'),
            'IdleFuseProtection'           => $this->Translate('Idle to protect the main fuse'),
            'IdleUpcomingFuseProtection'   => $this->Translate('Idle, fuse protection coming up'),
            'DischargingFuseProtection'    => $this->Translate('Discharging to protect the main fuse'),
            'ChargingForGridRewards'       => $this->Translate('Charging for Grid Rewards'),
            'DischargingForGridRewards'    => $this->Translate('Discharging for Grid Rewards'),
            'IdleForGridRewards'           => $this->Translate('Idle for Grid Rewards'),
            'DischargingBasicSelfConsumption' => $this->Translate('Discharging for own consumption'),
            'IdleSupportFrequencyReserve'  => $this->Translate('Idle for the grid frequency reserve'),
            'LimitedByFuseProtection'      => $this->Translate('Limited by fuse protection'),
            'LimitedByPowerTariff'         => $this->Translate('Limited by the power tariff'),
            'IdleEvExcessSolar'            => $this->Translate('Idle, surplus solar power goes to the car'),
            'Unknown'                      => $this->Translate('Unknown reason'),
        ];
        $key = (string) preg_replace('/^HomeBattery|Reason$/', '', $type);
        return $texts[$key] ?? $type;
    }

    private function BatteryPeriodText(string $key): string
    {
        $texts = [
            'TODAY' => $this->Translate('Today'),
            'WEEK'  => $this->Translate('This week'),
            'MONTH' => $this->Translate('This month'),
        ];
        return $texts[$key] ?? $key;
    }

    /** "16,41 € (Ersparnis 16,41 €, Grid Rewards 0,00 €)" - Gesamtwert vorn, Bestandteile in Klammern. */
    private function BatteryValueText(array $items): string
    {
        $names = [
            'EARNING_SAVINGS'      => $this->Translate('Savings'),
            'GRID_REWARD_INCL_VAT' => $this->Translate('Grid Rewards (incl. VAT)'),
        ];
        $total = '';
        $parts = [];
        foreach ($items as $v) {
            $kind = (string) ($v['kind'] ?? '?');
            $money = $this->BatteryMoney($v['value'] ?? null, (string) ($v['unit'] ?? ''));
            if ($kind === 'TOTAL') {
                $total = $money;
            } else {
                $parts[] = ($names[$kind] ?? $kind) . ' ' . $money;
            }
        }
        if ($total === '' && !$parts) {
            return $this->Translate('no data');
        }
        $detail = implode(', ', $parts);
        return $total === '' ? $detail : $total . ($detail === '' ? '' : ' (' . $detail . ')');
    }

    private function BatteryMoney($value, string $unit): string
    {
        if (!is_numeric($value)) {
            return '–';
        }
        // Translate('.') liefert im Deutschen das Komma
        $text = number_format((float) $value, 2, $this->Translate('.'), '');
        return $text . ' ' . ($unit === 'EUR' ? '€' : $unit);
    }
}
