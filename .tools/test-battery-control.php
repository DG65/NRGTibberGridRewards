<?php
declare(strict_types=1);

// Prüfstand "Smart-Modus des Speichers schalten" (seit 2.17.0, libs/BatteryControl.php). Lädt das ECHTE
// module.php; Netzwerk und Symcon sind Stubs. Befehl und Antworten entsprechen dem Mitschnitt der
// Tibber-App vom 30.12.2026. Aufruf: php .tools/test-battery-control.php (0 = alles bestanden)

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

class TgrControlTest extends TibberGridReward {
    protected function ProviderHttp(string $method, string $url, array $headers, ?string $body): array {
        global $S;
        $S['calls'][] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => (string) $body];
        return $S['answer'];
    }
}
$m = (new ReflectionClass('TgrControlTest'))->newInstanceWithoutConstructor();

$fails = 0;
function expect(string $label, bool $ok, string $detail = ''): void {
    global $fails;
    echo ($ok ? 'OK    ' : 'FEHLER') . " $label" . (($detail !== '' && !$ok) ? "\n        -> $detail" : '') . "\n";
    if (!$ok) { $fails++; }
}
function answer(string $mode): array {
    return ['status' => 200, 'error' => '', 'body' => json_encode(['data' => ['me' => ['home' => ['battery' => [
        'setSmartControl' => ['currentOperationMode' => $mode]]]]]])];
}
function fresh(): void {
    global $S;
    $S = [
        'props' => ['Provider' => 'tibber', 'Email' => 'test@example.invalid', 'Home_ID' => 'h1'],
        'attrs' => ['PasswordSecret' => 'geheim', 'JWT' => 'x.y.z', 'JWT_Exp' => time() + 3600,
            'LastRealStatus' => json_encode(['flexDevices' => [
                ['__typename' => 'GridRewardBattery', 'batteryId' => 'bat-1', 'make' => 'Testmarke'],
                ['__typename' => 'GridRewardVehicle', 'vehicleId' => 'car-1'],
            ]])],
        'answer' => answer('SMART_SELF_CONSUMPTION'), 'calls' => [], 'writes' => 0,
    ];
}

echo "== Ein- und ausschalten\n";
fresh();
$r = $m->SetBatterySmartControl('bat-1', true);
$sent = json_decode($S['calls'][0]['body'] ?? '', true);
expect('Einschalten gemeldet', $r['success'] === true && $r['currentOperationMode'] === 'SMART_SELF_CONSUMPTION' && $r['error'] === null, json_encode($r));
expect('contractVersion 1.0', $r['contractVersion'] === '1.0');
expect('Genau eine Anfrage an die App-API mit Anmeldung', count($S['calls']) === 1
    && $S['calls'][0]['url'] === 'https://app.tibber.com/v4/gql' && in_array('Authorization: Bearer x.y.z', $S['calls'][0]['headers'], true));
expect('Befehl wie im Mitschnitt', ($sent['operationName'] ?? '') === 'SetSmartControl'
    && strpos($sent['query'] ?? '', 'setSmartControl(enabled: $enabled)') !== false
    && ($sent['variables'] ?? null) === ['homeId' => 'h1', 'batteryId' => 'bat-1', 'enabled' => true], $S['calls'][0]['body'] ?? '');
expect('Keine Variable geschrieben', $S['writes'] === 0);
fresh();
$S['answer'] = answer('BASIC');
$r = $m->SetBatterySmartControl('bat-1', false);
$sent = json_decode($S['calls'][0]['body'], true);
expect('Ausschalten: Wert ist echtes false', $r['success'] && $r['currentOperationMode'] === 'BASIC' && $sent['variables']['enabled'] === false);

echo "== Abgewiesen ohne Netzabfrage\n";
foreach (['' => 'leere Kennung', 'car-1' => 'Fahrzeug statt Speicher', 'bat-9' => 'fremde Kennung'] as $id => $label) {
    fresh();
    $r = $m->SetBatterySmartControl((string) $id, true);
    expect("Abgewiesen: $label", $r['success'] === false && count($S['calls']) === 0, json_encode($r));
}
fresh();
$S['props']['Provider'] = 'octopus';
expect('Abgewiesen: anderer Anbieter', $m->SetBatterySmartControl('bat-1', true)['success'] === false && count($S['calls']) === 0);
fresh();
$S['attrs']['PasswordSecret'] = '';
expect('Abgewiesen: keine Anmeldung', $m->SetBatterySmartControl('bat-1', true)['success'] === false && count($S['calls']) === 0);
fresh();
$S['props']['Home_ID'] = '';
expect('Abgewiesen: kein Zuhause', $m->SetBatterySmartControl('bat-1', true)['success'] === false && count($S['calls']) === 0);

echo "== Fehler von Tibber\n";
foreach ([
    'Fehlertext' => [['status' => 200, 'error' => '', 'body' => json_encode(['errors' => [['message' => 'nicht erlaubt']]])], 'nicht erlaubt'],
    'HTTP 502' => [['status' => 502, 'error' => '', 'body' => '<html>'], 'HTTP 502'],
    'keine Verbindung' => [['status' => 0, 'error' => 'cURL: timeout', 'body' => ''], 'cURL: timeout'],
    'Antwort ohne Modus' => [['status' => 200, 'error' => '', 'body' => '{"data":{"me":{"home":{"battery":null}}}}'], 'HTTP 200'],
] as $label => [$ans, $needle]) {
    fresh();
    $S['answer'] = $ans;
    $r = $m->SetBatterySmartControl('bat-1', true);
    expect("Kein Erfolg: $label", $r['success'] === false && strpos((string) $r['error'], $needle) !== false && $r['currentOperationMode'] === null, json_encode($r));
}

echo "\n" . ($fails === 0 ? 'Alles bestanden.' : "$fails Fehler.") . "\n";
exit($fails === 0 ? 0 : 1);
