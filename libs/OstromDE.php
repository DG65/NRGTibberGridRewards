<?php

declare(strict_types=1);

/**
 * Ostrom (Simply Dynamic / Simply Fair) - Kundenzugang über die Ostrom-API (developer.ostrom-api.io).
 *
 * Reine Anbindungsklasse ohne Symcon-Abhängigkeit (testbar): Die HTTP-Anfrage kommt als Funktion von außen,
 * die Zeit als Parameter. Zugangsdaten werden nicht gespeichert oder ausgegeben - das ist Sache des Aufrufers.
 *
 * Beleg (Stand 30.12.2026): offizielle Doku docs.ostrom-api.io (Authentifizierung, Spotpreise, Verträge) und
 * die evcc-Anbindung (tariff/ostrom.go). An einem echten Ostrom-Konto ist die Anbindung NICHT geprüft
 * (kein Testkonto vorhanden). Der Zugang ist ein "Kundenzugang" mit Client-ID und Client-Secret aus dem
 * Ostrom-Entwicklerportal (Anmeldung dort mit den Zugangsdaten der Ostrom-App), ohne Partnervertrag.
 *
 * Die HTTP-Funktion: function(string $method, string $url, array $headers, ?string $body): array
 * mit der Antwort ['status' => int (0 = keine Verbindung), 'body' => string, 'error' => string].
 */
class OstromDE
{
    public const API = 'https://production.ostrom-api.io';
    public const AUTH = 'https://auth.production.ostrom-api.io';

    /** @var callable */
    private $http;

    public function __construct(callable $http)
    {
        $this->http = $http;
    }

    /** @return array{ok:bool,error:string,code:string,status:int,json:?array} */
    private function call(string $method, string $url, array $headers, ?string $body): array
    {
        $answer = ($this->http)($method, $url, $headers, $body);
        $status = (int) ($answer['status'] ?? 0);
        if ($status === 0) {
            return ['ok' => false, 'error' => (string) ($answer['error'] ?? 'no connection'), 'code' => 'NETWORK', 'status' => 0, 'json' => null];
        }
        $json = json_decode((string) ($answer['body'] ?? ''), true);
        if ($status >= 400) {
            $detail = is_array($json) ? substr((string) ($json['detail'] ?? ($json['error_description'] ?? ($json['error'] ?? ''))), 0, 200) : '';
            $code = $status === 401 || $status === 403 ? 'AUTH' : ($status === 429 ? 'RATE_LIMIT' : 'HTTP');
            return ['ok' => false, 'error' => 'HTTP ' . $status . ($detail !== '' ? ': ' . $detail : ''), 'code' => $code, 'status' => $status, 'json' => is_array($json) ? $json : null];
        }
        return ['ok' => is_array($json), 'error' => is_array($json) ? '' : 'unexpected answer', 'code' => is_array($json) ? '' : 'FORMAT', 'status' => $status, 'json' => is_array($json) ? $json : null];
    }

    /**
     * Anmeldung mit Client-ID und Client-Secret (OAuth2 Client Credentials). Die Zugangsdaten gehen im
     * Basic-Kopf mit, nicht im Text der Anfrage.
     *
     * @return array{ok:bool,error:string,code:string,token:string,exp:int}
     */
    public function Login(string $clientId, string $clientSecret, int $now): array
    {
        $r = $this->call('POST', self::AUTH . '/oauth2/token', [
            'Authorization: Basic ' . base64_encode($clientId . ':' . $clientSecret),
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
        ], 'grant_type=client_credentials');
        $token = (string) ($r['json']['access_token'] ?? '');
        if (!$r['ok'] || $token === '') {
            return ['ok' => false, 'error' => $r['error'] !== '' ? $r['error'] : 'no token', 'code' => $r['code'] !== '' ? $r['code'] : 'FORMAT', 'token' => '', 'exp' => 0];
        }
        $ttl = (int) ($r['json']['expires_in'] ?? 3600);
        return ['ok' => true, 'error' => '', 'code' => '', 'token' => $token, 'exp' => $now + ($ttl > 0 ? $ttl : 3600)];
    }

    private static function bearer(string $token): array
    {
        return ['Authorization: Bearer ' . $token, 'Accept: application/json'];
    }

    /**
     * Stromverträge des Zugangs. Die Postleitzahl braucht die Preisabfrage, sonst kommen Steuern und
     * Abgaben als 0 zurück.
     *
     * @return array{ok:bool,error:string,code:string,contracts:array<int,array{id:string,product:string,status:string,zip:string,city:string}>}
     */
    public function Contracts(string $token): array
    {
        $r = $this->call('GET', self::API . '/contracts', self::bearer($token), null);
        $out = [];
        foreach (($r['json']['data'] ?? []) as $c) {
            if (!is_array($c) || !isset($c['id'])) {
                continue;
            }
            if (isset($c['type']) && strtoupper((string) $c['type']) !== 'ELECTRICITY') {
                continue;
            }
            $out[] = [
                'id'      => (string) $c['id'], // laut Beschreibung Zeichenkette, evcc liest eine Zahl - beides wird angenommen
                'product' => (string) ($c['productCode'] ?? ''),
                'status'  => (string) ($c['status'] ?? ''),
                'zip'     => (string) ($c['address']['zip'] ?? ''),
                'city'    => (string) ($c['address']['city'] ?? ''),
            ];
        }
        return ['ok' => $r['ok'], 'error' => $r['error'], 'code' => $r['code'], 'contracts' => $out];
    }

    /**
     * Spotpreise für heute und morgen (lokale Tage). Endpreis je Slot = Börsenpreis + Steuern und Abgaben,
     * beides inklusive Mehrwertsteuer, in ct/kWh. Der Börsenpreis netto ist der Energieanteil.
     *
     * @param string $resolution 'QUARTER_HOUR' oder 'HOUR'
     * @return array{ok:bool,error:string,code:string,slots:array}
     */
    public function PriceSlots(string $token, string $zip, string $resolution, int $now): array
    {
        $from = mktime(0, 0, 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
        $to = mktime(0, 0, 0, (int) date('n', $now), (int) date('j', $now) + 2, (int) date('Y', $now));
        $query = http_build_query(array_filter([
            'startDate'  => gmdate('Y-m-d\TH:i:s.000\Z', $from),
            'endDate'    => gmdate('Y-m-d\TH:i:s.000\Z', $to),
            'resolution' => $resolution,
            'zip'        => $zip,
        ], fn ($v) => $v !== ''));
        $r = $this->call('GET', self::API . '/spot-prices?' . $query, self::bearer($token), null);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => $r['error'], 'code' => $r['code'], 'slots' => []];
        }
        $slots = self::normalize($r['json']['data'] ?? [], $resolution === 'HOUR' ? 3600 : 900);
        return ['ok' => count($slots) > 0, 'error' => count($slots) > 0 ? '' : 'no prices', 'code' => count($slots) > 0 ? '' : 'NO_PRICES', 'slots' => $slots];
    }

    /**
     * Rohdaten in das Verbund-Format. Die Slot-Breite ergibt sich aus dem Abstand zum nächsten Eintrag, der
     * letzte übernimmt die des vorherigen ($default, wenn nur einer da ist).
     *
     * @param array<int,mixed> $items
     * @return array<int,array>
     */
    public static function normalize(array $items, int $default): array
    {
        $rows = [];
        foreach ($items as $i) {
            if (!is_array($i) || !isset($i['date'], $i['grossKwhPrice']) || !is_numeric($i['grossKwhPrice'])) {
                continue;
            }
            $start = strtotime((string) $i['date']);
            if ($start === false) {
                continue;
            }
            $rows[] = [$start, $i];
        }
        usort($rows, fn ($a, $b) => $a[0] <=> $b[0]);

        $out = [];
        $last = $default;
        foreach ($rows as $k => [$start, $i]) {
            $width = isset($rows[$k + 1]) ? ($rows[$k + 1][0] - $start) : $last;
            if ($width <= 0) {
                continue; // doppelter Eintrag
            }
            $last = $width;
            $gross = (float) $i['grossKwhPrice'] + (isset($i['grossKwhTaxAndLevies']) && is_numeric($i['grossKwhTaxAndLevies']) ? (float) $i['grossKwhTaxAndLevies'] : 0.0);
            $slot = [
                'start' => $start, 'end' => $start + $width, 'price' => round($gross, 4),
                'basis' => 'endkunde', 'netzentgelt' => 'enthalten',
                'level' => null, 'level_tibber' => null,
            ];
            if (isset($i['netKwhPrice']) && is_numeric($i['netKwhPrice'])) {
                $net = (float) $i['netKwhPrice'];
                $slot['energyNet'] = round($net, 4); // Energieanteil netto, ct/kWh (Börsenpreis ohne Mehrwertsteuer)
                if ($net > 0 && (float) $i['grossKwhPrice'] > 0) {
                    $vat = round(((float) $i['grossKwhPrice'] / $net - 1) * 100, 1);
                    if ($vat >= 0 && $vat <= 30) {
                        $slot['vat'] = $vat;
                    }
                }
            }
            $out[] = $slot;
        }
        return $out;
    }
}
