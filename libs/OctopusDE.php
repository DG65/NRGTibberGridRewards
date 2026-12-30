<?php

declare(strict_types=1);

/**
 * Octopus Energy Deutschland - Kundenzugang über die Kraken-GraphQL-Schnittstelle.
 *
 * Reine Anbindungsklasse ohne Symcon-Abhängigkeit (testbar): Die HTTP-Anfrage kommt als Funktion von außen,
 * die Zeit als Parameter. Keine Zugangsdaten werden gespeichert oder ausgegeben - das ist Sache des Aufrufers.
 *
 * Beleg der Schnittstelle (Stand 30.12.2026): Quellcode der Home-Assistant-Integration thecem/octopus_germany
 * und von evcc (tariff/octopusde.go). Der Endpunkt wird von Octopus nicht in einer eigenen Doku für Deutschland
 * veröffentlicht, sondern stammt aus dem Octopus-Blogbeitrag "dynamisch-sparen-per-api". An einem echten
 * Octopus-Konto ist die Anbindung NICHT geprüft (kein Testkonto vorhanden).
 *
 * Die HTTP-Funktion: function(string $method, string $url, array $headers, ?string $body): array
 * mit der Antwort ['status' => int (0 = keine Verbindung), 'body' => string, 'error' => string].
 */
class OctopusDE
{
    public const ENDPOINT = 'https://api.oeg-kraken.energy/v1/graphql/';

    /** Fehlercodes der Kraken-Schnittstelle, die der Aufrufer unterscheiden muss. */
    public const ERR_TOKEN_EXPIRED = 'KT-CT-1124';
    public const ERR_RATE_LIMIT = 'KT-CT-1199';
    public const ERR_NO_DISPATCH_SUPPORT = 'KT-CT-4301';
    public const ERR_DISPATCH_TEMPORARY = 'KT-CT-4340';

    /** @var callable */
    private $http;

    public function __construct(callable $http)
    {
        $this->http = $http;
    }

    /**
     * Eine GraphQL-Anfrage. Das Anmelde-Token steht OHNE Präfix im Authorization-Kopf (so verlangt es Kraken,
     * belegt in beiden Referenzimplementierungen).
     *
     * @return array{ok:bool,error:string,code:string,status:int,data:?array}
     */
    private function gql(string $query, array $variables, ?string $token): array
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($token !== null && $token !== '') {
            $headers[] = 'Authorization: ' . $token;
        }
        $payload = ['query' => $query];
        if ($variables) {
            $payload['variables'] = $variables;
        }
        $answer = ($this->http)('POST', self::ENDPOINT, $headers, json_encode($payload));
        $status = (int) ($answer['status'] ?? 0);
        if ($status === 0) {
            return ['ok' => false, 'error' => (string) ($answer['error'] ?? 'no connection'), 'code' => 'NETWORK', 'status' => 0, 'data' => null];
        }
        $json = json_decode((string) ($answer['body'] ?? ''), true);
        if (!is_array($json)) {
            return ['ok' => false, 'error' => 'HTTP ' . $status, 'code' => 'HTTP', 'status' => $status, 'data' => null];
        }
        if (!empty($json['errors']) && is_array($json['errors'])) {
            $first = $json['errors'][0] ?? [];
            $code = (string) ($first['extensions']['errorCode'] ?? '');
            $message = substr((string) ($first['message'] ?? 'error'), 0, 200);
            // Teilantworten (z. B. nur ein Gerät ohne Einsatzplan) bleiben mit data erhalten
            return ['ok' => false, 'error' => $message, 'code' => $code !== '' ? $code : 'GRAPHQL', 'status' => $status,
                'data' => is_array($json['data'] ?? null) ? $json['data'] : null];
        }
        if ($status >= 400) {
            return ['ok' => false, 'error' => 'HTTP ' . $status, 'code' => 'HTTP', 'status' => $status, 'data' => null];
        }
        return ['ok' => true, 'error' => '', 'code' => '', 'status' => $status, 'data' => is_array($json['data'] ?? null) ? $json['data'] : []];
    }

    /**
     * Anmeldung mit E-Mail und Passwort.
     *
     * @return array{ok:bool,error:string,code:string,token:string,exp:int}
     */
    public function Login(string $email, string $password, int $now): array
    {
        $r = $this->gql(
            'mutation krakenTokenAuthentication($email: String!, $password: String!) { obtainKrakenToken(input: { email: $email, password: $password }) { token payload } }',
            ['email' => $email, 'password' => $password],
            null
        );
        $token = (string) ($r['data']['obtainKrakenToken']['token'] ?? '');
        if (!$r['ok'] || $token === '') {
            return ['ok' => false, 'error' => $r['error'] !== '' ? $r['error'] : 'no token', 'code' => $r['code'], 'token' => '', 'exp' => 0];
        }
        $payload = $r['data']['obtainKrakenToken']['payload'] ?? null;
        $exp = is_array($payload) ? (int) ($payload['exp'] ?? 0) : 0;
        if ($exp <= 0) {
            $exp = self::jwtExp($token) ?: ($now + 3600);
        }
        return ['ok' => true, 'error' => '', 'code' => '', 'token' => $token, 'exp' => $exp];
    }

    /** Ablaufzeit (Unix) aus einem JWT, 0 wenn nicht lesbar. */
    public static function jwtExp(string $jwt): int
    {
        $parts = explode('.', $jwt);
        if (count($parts) < 2) {
            return 0;
        }
        $b = strtr($parts[1], '-_', '+/');
        $b .= str_repeat('=', (4 - strlen($b) % 4) % 4);
        $payload = json_decode((string) base64_decode($b), true);
        return is_array($payload) ? (int) ($payload['exp'] ?? 0) : 0;
    }

    /**
     * Konten des Zugangs.
     *
     * @return array{ok:bool,error:string,code:string,accounts:array<int,array{number:string,status:string}>}
     */
    public function Accounts(string $token): array
    {
        $r = $this->gql('query { viewer { accounts { number status } } }', [], $token);
        $out = [];
        foreach (($r['data']['viewer']['accounts'] ?? []) as $a) {
            if (is_array($a) && !empty($a['number'])) {
                $out[] = ['number' => (string) $a['number'], 'status' => (string) ($a['status'] ?? '')];
            }
        }
        return ['ok' => $r['ok'], 'error' => $r['error'], 'code' => $r['code'], 'accounts' => $out];
    }

    private const RATE_FIELDS = 'latestGrossUnitRateCentsPerKwh netUnitRateCentsPerKwh';

    /**
     * Preise des aktiven Stromvertrags (dynamisch über die Prognose, sonst fester oder zeitabhängiger Tarif).
     *
     * @return array{ok:bool,error:string,code:string,slots:array,product:string,dynamic:bool}
     */
    public function PriceSlots(string $token, string $account, int $now): array
    {
        $info = '__typename'
            . ' ... on SimpleProductUnitRateInformation { ' . self::RATE_FIELDS . ' }'
            . ' ... on TimeOfUseProductUnitRateInformation { rates { ' . self::RATE_FIELDS . ' timeslotName timeslotActivationRules { activeFromTime activeToTime } } }';
        $query = 'query($accountNumber: String!) { account(accountNumber: $accountNumber) { allProperties { electricityMalos { agreements {'
            . ' isActive validFrom validTo product { code fullName isTimeOfUse }'
            . ' unitRateInformation { ' . $info . ' }'
            . ' unitRateForecast { validFrom validTo unitRateInformation { ' . $info . ' } }'
            . ' } } } } }';
        $r = $this->gql($query, ['accountNumber' => $account], $token);
        $empty = ['ok' => false, 'error' => $r['error'], 'code' => $r['code'], 'slots' => [], 'product' => '', 'dynamic' => false];
        if (!$r['ok']) {
            return $empty;
        }
        $agreement = null;
        foreach (($r['data']['account']['allProperties'] ?? []) as $property) {
            foreach (($property['electricityMalos'] ?? []) as $malo) {
                foreach (($malo['agreements'] ?? []) as $ag) {
                    if (is_array($ag) && !empty($ag['isActive'])) {
                        $agreement = $ag;
                        break 3;
                    }
                }
            }
        }
        if ($agreement === null) {
            return ['ok' => false, 'error' => 'no active electricity agreement', 'code' => 'NO_AGREEMENT'] + $empty;
        }
        $slots = self::normalize($agreement, $now);
        return [
            'ok' => count($slots) > 0, 'error' => count($slots) > 0 ? '' : 'no prices in the agreement', 'code' => count($slots) > 0 ? '' : 'NO_PRICES',
            'slots' => $slots,
            'product' => (string) ($agreement['product']['fullName'] ?? ($agreement['product']['code'] ?? '')),
            'dynamic' => !empty($agreement['unitRateForecast']),
        ];
    }

    /** ct/kWh aus einem Kraken-Wert (Zeichenkette oder Zahl), null wenn nicht lesbar. */
    private static function ct($v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = is_string($v) ? str_replace(',', '.', trim($v)) : $v;
        return is_numeric($s) ? (float) $s : null;
    }

    /** Ein Preis-Slot im Verbund-Format. $net/$gross in ct/kWh, Endpreis brutto. */
    private static function slot(int $start, int $end, float $gross, ?float $net): array
    {
        $slot = [
            'start' => $start, 'end' => $end, 'price' => round($gross, 4),
            'basis' => 'endkunde', 'netzentgelt' => 'enthalten',
            'level' => null, 'level_tibber' => null,
        ];
        if ($net !== null && $net > 0) {
            $vat = round(($gross / $net - 1) * 100, 1);
            if ($vat >= 0 && $vat <= 30) {
                $slot['vat'] = $vat; // aus Brutto/Netto abgeleitet, nicht angenommen
            }
        }
        return $slot;
    }

    /**
     * Preis eines unitRateInformation-Blocks als [brutto, netto] (nur einfache Tarife und der erste Satz eines
     * zeitabhängigen Blocks - so wird die Prognose eines dynamischen Tarifs geliefert).
     *
     * @return array{0:?float,1:?float}
     */
    private static function firstRate(array $info): array
    {
        if (isset($info['rates'][0]) && is_array($info['rates'][0])) {
            $info = $info['rates'][0];
        }
        return [self::ct($info['latestGrossUnitRateCentsPerKwh'] ?? null), self::ct($info['netUnitRateCentsPerKwh'] ?? null)];
    }

    /** "HH:MM:SS" -> Sekunden seit Mitternacht, null bei ungültigem Format. */
    private static function secs(string $t): ?int
    {
        return preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', trim($t), $m) ? ((int) $m[1] * 3600 + (int) $m[2] * 60 + (int) ($m[3] ?? 0)) : null;
    }

    /** Mitternacht (lokale Zeit) des Tages $now + $offset Tage, sommerzeitfest. */
    private static function midnight(int $now, int $offset): int
    {
        return mktime(0, 0, 0, (int) date('n', $now), (int) date('j', $now) + $offset, (int) date('Y', $now));
    }

    /**
     * Wandelt eine Vertrags-Antwort in Preis-Slots für heute und morgen (lokale Tage).
     *
     * @return array<int,array>
     */
    public static function normalize(array $agreement, int $now): array
    {
        $from = self::midnight($now, 0);
        $to = self::midnight($now, 2); // Ende von morgen
        $slots = [];

        // 1) dynamischer Tarif: Prognose mit fertigen Zeitabschnitten
        foreach (($agreement['unitRateForecast'] ?? []) as $f) {
            if (!is_array($f) || !is_array($f['unitRateInformation'] ?? null)) {
                continue;
            }
            $start = strtotime((string) ($f['validFrom'] ?? ''));
            $end = strtotime((string) ($f['validTo'] ?? ''));
            [$gross, $net] = self::firstRate($f['unitRateInformation']);
            if ($start === false || $end === false || $end <= $start || $gross === null || $end <= $from || $start >= $to) {
                continue;
            }
            $slots[] = self::slot($start, $end, $gross, $net);
        }
        if ($slots) {
            usort($slots, fn ($a, $b) => $a['start'] <=> $b['start']);
            return $slots;
        }

        // 2) fester oder zeitabhängiger Tarif aus unitRateInformation
        $info = is_array($agreement['unitRateInformation'] ?? null) ? $agreement['unitRateInformation'] : [];
        if (isset($info['rates']) && is_array($info['rates'])) {
            foreach ($info['rates'] as $rate) {
                $gross = self::ct($rate['latestGrossUnitRateCentsPerKwh'] ?? null);
                $net = self::ct($rate['netUnitRateCentsPerKwh'] ?? null);
                if ($gross === null) {
                    continue;
                }
                $rules = is_array($rate['timeslotActivationRules'] ?? null) ? $rate['timeslotActivationRules'] : [];
                if (!$rules) { // ohne Zeitregel gilt der Satz ganztägig
                    $rules = [['activeFromTime' => '00:00:00', 'activeToTime' => '00:00:00']];
                }
                for ($d = -1; $d <= 1; $d++) {
                    $day = self::midnight($now, $d);
                    foreach ($rules as $rule) {
                        $a = self::secs((string) ($rule['activeFromTime'] ?? ''));
                        $b = self::secs((string) ($rule['activeToTime'] ?? ''));
                        if ($a === null || $b === null) {
                            continue;
                        }
                        $start = mktime(0, 0, $a, (int) date('n', $day), (int) date('j', $day), (int) date('Y', $day));
                        $end = mktime(0, 0, $b, (int) date('n', $day), (int) date('j', $day), (int) date('Y', $day));
                        if ($end <= $start) {
                            $end = mktime(0, 0, $b, (int) date('n', $day), (int) date('j', $day) + 1, (int) date('Y', $day)); // über Mitternacht
                        }
                        $start = max($start, $from);
                        $end = min($end, $to);
                        if ($end > $start) {
                            $slots[] = self::slot($start, $end, $gross, $net);
                        }
                    }
                }
            }
            usort($slots, fn ($a, $b) => $a['start'] <=> $b['start']);
            return $slots;
        }

        [$gross, $net] = self::firstRate($info);
        if ($gross !== null) { // ein Preis für jeden der beiden Tage
            $slots[] = self::slot($from, self::midnight($now, 1), $gross, $net);
            $slots[] = self::slot(self::midnight($now, 1), $to, $gross, $net);
        }
        return $slots;
    }

    /**
     * Geräte des Kontos (Fahrzeuge, Heimspeicher, Ladepunkte), die Intelligent Octopus steuern kann.
     *
     * @return array{ok:bool,error:string,code:string,devices:array<int,array{id:string,name:string,type:string,provider:string}>}
     */
    public function Devices(string $token, string $account): array
    {
        $r = $this->gql('query($accountNumber: String!) { devices(accountNumber: $accountNumber) { id name deviceType provider } }', ['accountNumber' => $account], $token);
        $out = [];
        foreach (($r['data']['devices'] ?? []) as $d) {
            if (!is_array($d) || empty($d['id'])) {
                continue;
            }
            $type = strtoupper((string) ($d['deviceType'] ?? ''));
            $out[] = [
                'id'       => (string) $d['id'],
                'name'     => (string) ($d['name'] ?? ''),
                'type'     => (strpos($type, 'BATTER') !== false) ? 'battery' : 'vehicle',
                'provider' => (string) ($d['provider'] ?? ''),
            ];
        }
        return ['ok' => $r['ok'], 'error' => $r['error'], 'code' => $r['code'], 'devices' => $out];
    }

    /**
     * Geplante Ladeabschnitte eines Geräts (Intelligent Octopus). Ein Gerät ohne Unterstützung liefert eine leere
     * Liste und keinen Fehler.
     *
     * @return array{ok:bool,error:string,code:string,dispatches:array<int,array{start:int,end:int,energyKwh:float,type:string}>}
     */
    public function Dispatches(string $token, string $deviceId): array
    {
        $r = $this->gql('query { flexPlannedDispatches(deviceId: ' . json_encode($deviceId) . ') { start end energyAddedKwh type } }', [], $token);
        if (!$r['ok'] && $r['code'] === self::ERR_NO_DISPATCH_SUPPORT) {
            return ['ok' => true, 'error' => '', 'code' => '', 'dispatches' => []];
        }
        $out = [];
        foreach (($r['data']['flexPlannedDispatches'] ?? []) as $d) {
            if (!is_array($d)) {
                continue;
            }
            $start = strtotime((string) ($d['start'] ?? ''));
            $end = strtotime((string) ($d['end'] ?? ''));
            if ($start === false || $end === false || $end <= $start) {
                continue;
            }
            $out[] = ['start' => $start, 'end' => $end, 'energyKwh' => (float) ($d['energyAddedKwh'] ?? 0), 'type' => (string) ($d['type'] ?? 'UNKNOWN')];
        }
        usort($out, fn ($a, $b) => $a['start'] <=> $b['start']);
        return ['ok' => $r['ok'], 'error' => $r['error'], 'code' => $r['code'], 'dispatches' => $out];
    }
}
