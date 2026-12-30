<?php
declare(strict_types=1);

// Prüfstand "Speicherdaten bei Tibber prüfen" (seit 2.17.0, libs/BatteryProbe.php). Lädt das ECHTE
// module.php; Netzwerk und Symcon sind Stubs. Die Antworten sind ERFUNDEN (Feldnamen aus dem Quellcode
// eines Community-Projekts) - er belegt die eigene Logik, NICHT, dass Tibber so antwortet.
// Aufruf: php .tools/test-battery-probe.php (0 = alles bestanden)

date_default_timezone_set('Europe/Berlin');

$S = [];
class IPSModule {
    public $InstanceID = 99;
    public function ReadPropertyString($n) { global $S; return $S['props'][$n] ?? ''; }
    public function ReadPropertyBoolean($n) { global $S; return $S['props'][$n] ?? false; }
    public function ReadPropertyInteger($n) { global $S; return $S['props'][$n] ?? 0; }
    public function ReadAttributeString($n) { global $S; return $S['attrs'][$n] ?? ''; }
    public function ReadAttributeInteger($n) { global $S; return $S['attrs'][$n] ?? 0; }
    public function WriteAttributeString($n, $v) { global $S; $S['attrs'][$n] = $v; }
    public function WriteAttributeInteger($n, $v) { global $S; $S['attrs'][$n] = $v; }
    public function Translate($t) { return $t; }
    public function SendDebug($a, $b, $c) {}
    public function SetValue($i, $v) { global $S; $S['writes']++; }
}

require __DIR__ . '/../TibberGridReward/module.php';

class TgrProbeTest extends TibberGridReward {
    protected function ProviderHttp(string $method, string $url, array $headers, ?string $body): array {
        global $S;
        $S['calls'][] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => (string) $body];
        foreach ($S['routes'] as $needle => $answer) {
            if (strpos((string) $body, (string) $needle) !== false) {
                return $answer;
            }
        }
        return ['status' => 0, 'body' => '', 'error' => 'cURL: no route'];
    }
}
$m = (new ReflectionClass('TgrProbeTest'))->newInstanceWithoutConstructor();

$fails = 0;
function expect(string $label, bool $ok, string $detail = ''): void {
    global $fails;
    echo ($ok ? 'OK    ' : 'FEHLER') . " $label" . (($detail !== '' && !$ok) ? "\n        -> $detail" : '') . "\n";
    if (!$ok) { $fails++; }
}
$jwt = 'x.y.z';
function fresh(array $devices): void {
    global $S, $jwt;
    $S = [
        'props' => ['Provider' => 'tibber', 'Email' => 'test@example.invalid', 'Home_ID' => 'h1'],
        'attrs' => ['PasswordSecret' => 'geheim', 'JWT' => $jwt, 'JWT_Exp' => time() + 3600,
            'LastRealStatus' => json_encode(['flexDevices' => $devices])],
        'routes' => [], 'calls' => [], 'writes' => 0,
    ];
}
function ok(string $field, $data): array {
    return ['status' => 200, 'body' => json_encode(['data' => ['me' => ['home' => [$field => $data]]]]), 'error' => ''];
}
$battery = ['__typename' => 'GridRewardBattery', 'batteryId' => 'bat-1', 'shortName' => 'Keller', 'make' => 'Testmarke'];
$car = ['__typename' => 'GridRewardVehicle', 'vehicleId' => 'car-1', 'shortName' => 'Auto'];

echo "== Voraussetzungen (keine Netzabfrage)\n";
fresh([$car]);
$text = $m->ProbeBatteryData();
expect('Ohne Speicher: Hinweis, keine Abfrage', strpos($text, 'no battery') !== false && count($S['calls']) === 0, $text);
fresh([$battery]);
$S['props']['Provider'] = 'octopus';
$text = $m->ProbeBatteryData();
expect('Anderer Anbieter: Hinweis, keine Abfrage', strpos($text, 'only available with Tibber') !== false && count($S['calls']) === 0, $text);
fresh([$battery]);
$S['props']['Home_ID'] = '0';
expect('Ohne Zuhause: Hinweis, keine Abfrage', strpos($m->ProbeBatteryData(), 'Home_ID') !== false && count($S['calls']) === 0);
fresh([$battery]);
$S['attrs']['PasswordSecret'] = '';
expect('Ohne Anmeldung: Hinweis, keine Abfrage', strpos($m->ProbeBatteryData(), 'No credentials') !== false && count($S['calls']) === 0);
expect('GetBatteryProbe ohne Prüfung = {}', $m->GetBatteryProbe() === '{}');

echo "== Vollständige Antworten\n";
fresh([$car, $battery]);
$at = static fn(string $t): string => date('c', strtotime($t));
$S['routes'] = [
    'gridRewardsHistoryPeriod' => ok('gridRewardsHistoryPeriod', ['currency' => 'EUR', 'chart' => ['items' => [
        ['from' => $at('2026-12-28 00:00'), 'batteryRewards' => 0.41, 'vehicleRewards' => null, 'totalReward' => 0.41],
        ['from' => $at('2026-12-29 00:00'), 'batteryRewards' => null],
    ]]]),
    'batteryTimeline' => ok('batteryTimeline', [
        'energyFlow' => ['items' => [
            ['kind' => 'A', 'time' => $at('today 03:00'), 'charged' => 1.5, 'discharged' => 0],
            ['kind' => 'B', 'time' => $at('today 18:00'), 'charged' => 0, 'discharged' => 2],
        ]],
        'stateOfCharge' => ['items' => [['time' => $at('today 03:00'), 'stateOfCharge' => 12], ['time' => $at('today 18:00'), 'stateOfCharge' => 87]]],
    ]),
    'batteryActivityHistory' => ok('batteryActivityHistory', ['items' => [
        ['from' => $at('today 03:00'), 'to' => $at('today 04:00'), 'reason' => ['__typename' => 'TestGrund'], 'secondaryReason' => null],
        ['from' => $at('today 20:13'), 'to' => $at('today 20:16'), 'reason' => ['__typename' => 'HomeBatteryDischargingAtHighPrice'], 'secondaryReason' => null],
        ['from' => $at('today 20:19'), 'to' => $at('today 20:19'), 'reason' => ['__typename' => 'HomeBatteryNoActiveScheduleReason'], 'secondaryReason' => null],
    ]]),
    'aggregatedHistory' => ok('battery', ['aggregatedHistory' => ['periods' => [
        ['key' => 'TODAY', 'batteryValueItems' => []],
        ['key' => 'MONTH', 'batteryValueItems' => [['value' => 360.6643639801, 'unit' => 'EUR', 'kind' => 'TOTAL'],
            ['value' => 360.6643639801, 'unit' => 'EUR', 'kind' => 'EARNING_SAVINGS'], ['value' => 0, 'unit' => 'EUR', 'kind' => 'GRID_REWARD_INCL_VAT']]],
    ]]]),
];
$text = $m->ProbeBatteryData();
expect('Vier Abfragen', count($S['calls']) === 4, (string) count($S['calls']));
$onlyRead = true;
foreach ($S['calls'] as $c) {
    $query = json_decode($c['body'], true)['query'] ?? '';
    $onlyRead = $onlyRead && strpos($query, 'query(') === 0 && stripos($query, 'mutation') === false
        && $c['url'] === 'https://app.tibber.com/v4/gql' && in_array('Authorization: Bearer x.y.z', $c['headers'], true);
}
expect('Nur Abfragen (keine Änderung), App-API, mit Anmeldung', $onlyRead);
expect('Keine Variable geschrieben', $S['writes'] === 0);
expect('Speicher mit Name und Marke', strpos($text, 'Keller (Testmarke)') !== false, $text);
expect('Fahrplan zusammengefasst', strpos($text, '2 intervals from') !== false && strpos($text, 'charging in 1, discharging in 1') !== false, $text);
expect('Ladestand', strpos($text, 'State of charge: 12 to 87 %') !== false, $text);
expect('Aktivität', strpos($text, 'TestGrund') !== false, $text);
expect('Ertrag in Worten und gerundet', strpos($text, 'This month: 360.66 € (Savings 360.66 €, Grid Rewards (incl. VAT) 0.00 €)') !== false, $text);
expect('Zeitraum ohne Werte', strpos($text, 'Today: no data') !== false, $text);
expect('Gründe in Worten', strpos($text, 'Discharging at a high price') !== false && strpos($text, 'No active schedule') !== false && strpos($text, 'HomeBattery') === false, $text);
expect('Speicher-Prämie nur für Tage mit Wert', strpos($text, '28.12.: 0.41 €') !== false && strpos($text, '29.12.') === false, $text);
$raw = $m->GetBatteryProbe();
$stored = json_decode($raw, true);
expect('Rohantworten gemerkt', ($stored['batteries'][0]['timeline']['data']['energyFlow']['items'][0]['charged'] ?? null) === 1.5);
expect('Kein Passwort und kein Anmeldeschlüssel in den Rohantworten', strpos($raw, 'geheim') === false && strpos($raw, $jwt) === false);

echo "== Abgelehnte Abfragen\n";
fresh([$battery]);
$S['routes'] = [
    'gridRewardsHistoryPeriod' => ok('gridRewardsHistoryPeriod', null),
    'batteryTimeline' => ['status' => 400, 'body' => json_encode(['errors' => [['message' => 'Cannot query field "batteryTimeline"']]]), 'error' => ''],
    'batteryActivityHistory' => ['status' => 502, 'body' => '<html>', 'error' => ''],
    // Ertrag: keine Route = keine Verbindung
];
$text = $m->ProbeBatteryData();
expect('Tibbers Fehlertext wird gezeigt', strpos($text, 'Cannot query field "batteryTimeline"') !== false, $text);
expect('HTTP-Fehler ohne JSON', strpos($text, 'HTTP 502') !== false, $text);
expect('Keine Verbindung', strpos($text, 'cURL: no route') !== false, $text);
expect('Leere Antwort = keine Daten', strpos($text, 'Battery rewards per day (this month): no data') !== false, $text);
expect('Eine abgelehnte Abfrage stoppt die anderen nicht', count($S['calls']) === 4);

echo "== Formular\n";
$form = json_decode((string) file_get_contents(__DIR__ . '/../TibberGridReward/form.json'), true);
$button = null;
foreach ($form['actions'] as $a) {
    if (($a['name'] ?? '') === 'BtnProbeBattery') { $button = $a; }
}
expect('Schaltfläche vorhanden und zunächst unsichtbar', $button !== null && $button['visible'] === false);
expect('Schaltfläche ruft die Prüfung auf', ($button['onClick'] ?? '') === 'echo TIBBERGR_ProbeBatteryData($id);');

echo "\n" . ($fails === 0 ? 'Alles bestanden.' : "$fails Fehler.") . "\n";
exit($fails === 0 ? 0 : 1);
