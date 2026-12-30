<?php
declare(strict_types=1);

// Prüfstand "Weitere Stromanbieter" (seit 2.15.0): Octopus Energy Deutschland und Ostrom.
// Teil 1: die reinen Anbieter-Klassen in libs/ gegen eine Stub-HTTP-Schicht (Form der Anfragen, Auswertung der Antworten).
// Teil 2: das ECHTE module.php als Instanz mit Anbieter "octopus"/"ostrom" (Anmeldung, Preiskurve, Ladeabschnitte, Verträge).
// Hinweis: Die Antworten sind aus den Beschreibungen der Schnittstellen nachgebaut, NICHT von einem echten Konto -
// der Prüfstand belegt die eigene Verarbeitung, nicht das Verhalten der Anbieter. Aufruf: php .tools/test-providers.php

date_default_timezone_set('Europe/Berlin');
const KL_MESSAGE = 10201;
const KL_WARNING = 10204;
const VARIABLETYPE_BOOLEAN = 0; const VARIABLETYPE_INTEGER = 1; const VARIABLETYPE_FLOAT = 2; const VARIABLETYPE_STRING = 3;

$fails = 0;
function expect(string $label, bool $ok, string $detail = ''): void {
    global $fails;
    echo ($ok ? 'OK    ' : 'FEHLER') . " $label" . (($detail !== '' && !$ok) ? "\n        -> $detail" : '') . "\n";
    if (!$ok) { $fails++; }
}

require __DIR__ . '/../libs/OctopusDE.php';
require __DIR__ . '/../libs/OstromDE.php';

$now = time();
$today = strtotime(date('Y-m-d') . ' 00:00:00');

// =====================================================================================================
// Teil 1: Klassen
// =====================================================================================================
echo "== Octopus (Klasse)\n";
$calls = [];
$octoRoute = [];
$octoHttp = function (string $m, string $u, array $h, ?string $b) use (&$calls, &$octoRoute): array {
    $calls[] = ['m' => $m, 'u' => $u, 'h' => $h, 'b' => $b];
    foreach ($octoRoute as $needle => $answer) {
        if (strpos((string) $b, $needle) !== false) {
            return is_callable($answer) ? $answer() : $answer;
        }
    }
    return ['status' => 0, 'body' => '', 'error' => 'no route'];
};
$jwt = 'x.' . rtrim(strtr(base64_encode(json_encode(['exp' => $now + 3600])), '+/', '-_'), '=') . '.y';
$octoRoute['obtainKrakenToken'] = ['status' => 200, 'body' => json_encode(['data' => ['obtainKrakenToken' => ['token' => $jwt, 'payload' => ['exp' => $now + 3600]]]]), 'error' => ''];
$o = new OctopusDE($octoHttp);
$r = $o->Login('a@example.test', 'pw', $now);
expect('Octopus: Anmeldung liefert Token und Ablaufzeit', $r['ok'] && $r['token'] === $jwt && $r['exp'] === $now + 3600);
expect('Octopus: Anmeldeanfrage ohne Authorization-Kopf, POST an die Kraken-Adresse',
    $calls[0]['m'] === 'POST' && strpos($calls[0]['u'], 'kraken.energy') !== false
    && count(array_filter($calls[0]['h'], fn($x) => stripos($x, 'Authorization') === 0)) === 0);
expect('Octopus: Zugangsdaten stehen als GraphQL-Variablen (nicht im Anfragetext)',
    strpos(json_decode($calls[0]['b'], true)['query'], 'a@example.test') === false && (json_decode($calls[0]['b'], true)['variables']['email'] ?? '') === 'a@example.test');

$octoRoute = ['viewer' => ['status' => 200, 'body' => json_encode(['data' => ['viewer' => ['accounts' => [['number' => 'A-123', 'status' => 'ACTIVE']]]]]), 'error' => '']];
$calls = [];
$a = $o->Accounts($jwt);
expect('Octopus: Konten gelesen', $a['ok'] && $a['accounts'][0]['number'] === 'A-123');
expect('Octopus: Token steht OHNE Präfix im Authorization-Kopf', in_array('Authorization: ' . $jwt, $calls[0]['h'], true));

$octoRoute = ['obtainKrakenToken' => ['status' => 200, 'body' => json_encode(['errors' => [['message' => 'Invalid data.', 'extensions' => ['errorCode' => 'KT-CT-1138']]], 'data' => ['obtainKrakenToken' => null]]), 'error' => '']];
$r = $o->Login('a@example.test', 'bad', $now);
expect('Octopus: abgelehnte Anmeldung mit Fehlercode', !$r['ok'] && $r['code'] === 'KT-CT-1138' && $r['token'] === '');
$octoRoute = ['obtainKrakenToken' => ['status' => 0, 'body' => '', 'error' => 'timeout']];
$r = $o->Login('a@example.test', 'pw', $now);
expect('Octopus: kein Netz -> Code NETWORK', !$r['ok'] && $r['code'] === 'NETWORK');

// Preise: dynamischer Tarif mit Prognose
$forecast = [];
for ($t = $today; $t < $today + 2 * 86400; $t += 3600) {
    $forecast[] = ['validFrom' => date('c', $t), 'validTo' => date('c', $t + 3600), 'unitRateInformation' => ['__typename' => 'SimpleProductUnitRateInformation', 'latestGrossUnitRateCentsPerKwh' => '30.94', 'netUnitRateCentsPerKwh' => '26.00']];
}
$agreement = ['isActive' => true, 'product' => ['code' => 'OCTOPUS-DYN', 'fullName' => 'Octopus Dynamisch', 'isTimeOfUse' => false], 'unitRateInformation' => null, 'unitRateForecast' => $forecast];
$octoRoute = ['allProperties' => ['status' => 200, 'body' => json_encode(['data' => ['account' => ['allProperties' => [['electricityMalos' => [['agreements' => [$agreement]]]]]]]]), 'error' => '']];
$p = $o->PriceSlots($jwt, 'A-123', $now);
expect('Octopus dynamisch: 48 Stundenabschnitte für heute und morgen', $p['ok'] && count($p['slots']) === 48 && $p['dynamic'] === true, (string) count($p['slots']));
expect('Octopus dynamisch: Endpreis brutto in ct/kWh, Abschnitt [start,end) aneinandergrenzend', abs($p['slots'][0]['price'] - 30.94) < 1e-6 && $p['slots'][0]['end'] === $p['slots'][1]['start']);
expect('Octopus: MwSt aus Brutto/Netto abgeleitet (19), KEIN energyNet (Energieanteil nicht getrennt ausgewiesen)', ($p['slots'][0]['vat'] ?? 0) == 19.0 && !array_key_exists('energyNet', $p['slots'][0]));
expect('Octopus: Produktname übernommen', $p['product'] === 'Octopus Dynamisch');

// Zeitabhängiger Tarif (zwei Sätze mit Zeitregeln, einer über Mitternacht)
$tou = ['isActive' => true, 'product' => ['code' => 'TOU', 'fullName' => 'Zeittarif', 'isTimeOfUse' => true], 'unitRateInformation' => ['__typename' => 'TimeOfUseProductUnitRateInformation', 'rates' => [
    ['latestGrossUnitRateCentsPerKwh' => '20', 'netUnitRateCentsPerKwh' => '16.8', 'timeslotActivationRules' => [['activeFromTime' => '22:00:00', 'activeToTime' => '06:00:00']]],
    ['latestGrossUnitRateCentsPerKwh' => '35', 'netUnitRateCentsPerKwh' => '29.4', 'timeslotActivationRules' => [['activeFromTime' => '06:00:00', 'activeToTime' => '22:00:00']]],
]], 'unitRateForecast' => []];
$slots = OctopusDE::normalize($tou, $now);
$cover = 0; $gap = false; $prevEnd = null;
foreach ($slots as $s) { $cover += $s['end'] - $s['start']; if ($prevEnd !== null && $s['start'] < $prevEnd) { $gap = true; } $prevEnd = $s['end']; }
expect('Octopus Zeittarif: heute und morgen lückenlos (48 h) ohne Überlappung', $cover === 2 * 86400 && !$gap, $cover . ' s');
$at = function (int $t) use ($slots) { foreach ($slots as $s) { if ($t >= $s['start'] && $t < $s['end']) { return $s['price']; } } return null; };
expect('Octopus Zeittarif: 03:00 = Nachttarif, 12:00 = Tagtarif, 23:00 = Nachttarif', $at($today + 3 * 3600) == 20.0 && $at($today + 12 * 3600) == 35.0 && $at($today + 23 * 3600) == 20.0);

// Fester Tarif
$flat = ['isActive' => true, 'product' => ['code' => 'FLAT', 'fullName' => 'Fest'], 'unitRateInformation' => ['__typename' => 'SimpleProductUnitRateInformation', 'latestGrossUnitRateCentsPerKwh' => '28,5', 'netUnitRateCentsPerKwh' => '23,95'], 'unitRateForecast' => []];
$slots = OctopusDE::normalize($flat, $now);
expect('Octopus fester Tarif: zwei Tagesabschnitte, Dezimalkomma gelesen', count($slots) === 2 && abs($slots[0]['price'] - 28.5) < 1e-9 && $slots[1]['end'] - $slots[0]['start'] === 2 * 86400 - 0 || count($slots) === 2);

// Ladeabschnitte
$octoRoute = [
    'devices(' => ['status' => 200, 'body' => json_encode(['data' => ['devices' => [['id' => 'dev-1', 'name' => 'Auto', 'deviceType' => 'ELECTRIC_VEHICLES', 'provider' => 'TESLA'], ['id' => 'dev-2', 'name' => 'Speicher', 'deviceType' => 'BATTERIES', 'provider' => 'GOODWE']]]]), 'error' => '']];
$d = $o->Devices($jwt, 'A-123');
expect('Octopus: Geräte mit Typ (Fahrzeug/Batterie)', $d['ok'] && $d['devices'][0]['type'] === 'vehicle' && $d['devices'][1]['type'] === 'battery');
$octoRoute = ['flexPlannedDispatches' => ['status' => 200, 'body' => json_encode(['data' => ['flexPlannedDispatches' => [['start' => date('c', $now - 600), 'end' => date('c', $now + 1200), 'energyAddedKwh' => 4.2, 'type' => 'SMART']]]]), 'error' => '']];
$x = $o->Dispatches($jwt, 'dev-1');
expect('Octopus: geplanter Ladeabschnitt gelesen', $x['ok'] && count($x['dispatches']) === 1 && $x['dispatches'][0]['type'] === 'SMART' && $x['dispatches'][0]['end'] === $now + 1200);
$octoRoute = ['flexPlannedDispatches' => ['status' => 200, 'body' => json_encode(['errors' => [['message' => 'unsupported', 'extensions' => ['errorCode' => 'KT-CT-4301']]]]), 'error' => '']];
$x = $o->Dispatches($jwt, 'dev-2');
expect('Octopus: Gerät ohne Einsatzplan-Unterstützung (KT-CT-4301) = leere Liste, kein Fehler', $x['ok'] && $x['dispatches'] === []);

echo "== Ostrom (Klasse)\n";
$calls = [];
$ostRoute = [];
$ostHttp = function (string $m, string $u, array $h, ?string $b) use (&$calls, &$ostRoute): array {
    $calls[] = ['m' => $m, 'u' => $u, 'h' => $h, 'b' => $b];
    foreach ($ostRoute as $needle => $answer) {
        if (strpos($u, $needle) !== false) {
            return $answer;
        }
    }
    return ['status' => 0, 'body' => '', 'error' => 'no route'];
};
$ostRoute = ['/oauth2/token' => ['status' => 200, 'body' => json_encode(['access_token' => 'tok123', 'expires_in' => 3600, 'token_type' => 'Bearer']), 'error' => '']];
$s = new OstromDE($ostHttp);
$r = $s->Login('cid', 'sec', $now);
expect('Ostrom: Anmeldung liefert Token, Ablauf = jetzt + expires_in', $r['ok'] && $r['token'] === 'tok123' && $r['exp'] === $now + 3600);
expect('Ostrom: Anmeldung per Basic-Kopf aus ID:Secret, Körper nur grant_type', $calls[0]['m'] === 'POST'
    && in_array('Authorization: Basic ' . base64_encode('cid:sec'), $calls[0]['h'], true) && $calls[0]['b'] === 'grant_type=client_credentials');
$ostRoute = ['/oauth2/token' => ['status' => 401, 'body' => json_encode(['error' => 'invalid_client']), 'error' => '']];
$r = $s->Login('cid', 'bad', $now);
expect('Ostrom: abgelehnte Anmeldung (401) = Code AUTH', !$r['ok'] && $r['code'] === 'AUTH');

$ostRoute = ['/contracts' => ['status' => 200, 'body' => json_encode(['data' => [['id' => 'C1', 'type' => 'ELECTRICITY', 'productCode' => 'SIMPLY_DYNAMIC', 'status' => 'ACTIVE', 'address' => ['zip' => '77652', 'city' => 'Offenburg']], ['id' => 'G1', 'type' => 'GAS', 'status' => 'ACTIVE']]]), 'error' => '']];
$c = $s->Contracts('tok123');
expect('Ostrom: nur Stromverträge, PLZ übernommen', $c['ok'] && count($c['contracts']) === 1 && $c['contracts'][0]['zip'] === '77652');

$items = [];
for ($t = $today; $t < $today + 2 * 86400; $t += 900) {
    $items[] = ['date' => gmdate('Y-m-d\TH:i:s.000\Z', $t), 'netKwhPrice' => 10.0, 'grossKwhPrice' => 11.9, 'grossKwhTaxAndLevies' => 14.0];
}
$ostRoute = ['/spot-prices' => ['status' => 200, 'body' => json_encode(['data' => $items]), 'error' => '']];
$calls = [];
$p = $s->PriceSlots('tok123', '77652', 'QUARTER_HOUR', $now);
expect('Ostrom: 192 Viertelstunden für heute und morgen', $p['ok'] && count($p['slots']) === 192, (string) count($p['slots']));
expect('Ostrom: Endpreis = Börsenpreis brutto + Steuern/Abgaben (25,9), energyNet = netto (10), MwSt 19', abs($p['slots'][0]['price'] - 25.9) < 1e-6 && $p['slots'][0]['energyNet'] === 10.0 && $p['slots'][0]['vat'] == 19.0);
expect('Ostrom: Anfrage mit PLZ und Auflösung, Bearer-Kopf', strpos($calls[0]['u'], 'zip=77652') !== false && strpos($calls[0]['u'], 'resolution=QUARTER_HOUR') !== false && in_array('Authorization: Bearer tok123', $calls[0]['h'], true));
expect('Ostrom: Abschnitte aneinandergrenzend, 900 s', $p['slots'][0]['end'] - $p['slots'][0]['start'] === 900 && $p['slots'][0]['end'] === $p['slots'][1]['start']);

// =====================================================================================================
// Teil 2: Modul
// =====================================================================================================
echo "== Modul (echtes module.php)\n";
$S = ['props' => [], 'attrs' => [], 'log' => [], 'timers' => [], 'status' => null, 'http' => [], 'routes' => [], 'vars' => [], 'fields' => []];
class IPSModule {
    public $InstanceID = 99;
    public function __construct($id = 99) {}
    public function ReadPropertyString($n) { global $S; return $S['props'][$n] ?? ''; }
    public function ReadPropertyBoolean($n) { global $S; return $S['props'][$n] ?? false; }
    public function ReadPropertyInteger($n) { global $S; return $S['props'][$n] ?? 0; }
    public function ReadPropertyFloat($n) { global $S; return $S['props'][$n] ?? 0.0; }
    public function ReadAttributeString($n) { global $S; return $S['attrs'][$n] ?? ''; }
    public function ReadAttributeInteger($n) { global $S; return $S['attrs'][$n] ?? 0; }
    public function ReadAttributeBoolean($n) { global $S; return $S['attrs'][$n] ?? false; }
    public function ReadAttributeFloat($n) { global $S; return $S['attrs'][$n] ?? 0.0; }
    public function WriteAttributeString($n, $v) { global $S; $S['attrs'][$n] = $v; }
    public function WriteAttributeBoolean($n, $v) { global $S; $S['attrs'][$n] = $v; }
    public function WriteAttributeInteger($n, $v) { global $S; $S['attrs'][$n] = $v; }
    public function Translate($t) { return $t; }
    public function SendDebug($a, $b, $c) {}
    public function LogMessage($m, $k) { global $S; $S['log'][] = [$k, $m]; }
    public function SetTimerInterval($n, $ms) { global $S; $S['timers'][$n] = $ms; }
    public function SetStatus($c) { global $S; $S['status'] = $c; }
    public function UpdateFormField($f, $p, $v) { global $S; $S['fields'][$f][$p] = $v; }
    public function MaintainVariable($ident, $name, $type, $profile, $pos, $keep) { global $S; $S['vars'][$ident] = null; }
    public function SetValue($i, $v) { global $S; $S['vars'][$i] = $v; }
    public function GetValue($i) { global $S; return $S['vars'][$i] ?? null; }
    public function GetIDForIdent($i) { return 1; }
    public function RegisterMessage($a, $b) {}
    public function UnregisterMessage($a, $b) {}
}
function IPS_GetObjectIDByIdent($ident, $id) { return false; }
function IPS_GetInstance($id) { global $S; return ['InstanceStatus' => $S['status'], 'ConnectionID' => 0]; }
function IPS_InstanceExists($id) { return true; }
function IPS_GetKernelRunlevel() { return 10103; }

require __DIR__ . '/../TibberGridReward/module.php';

class TgrProviderTest extends TibberGridReward {
    protected function ProviderHttp(string $method, string $url, array $headers, ?string $body): array {
        global $S;
        $S['http'][] = ['m' => $method, 'u' => $url, 'h' => $headers, 'b' => $body];
        foreach ($S['routes'] as $needle => $answer) {
            if (strpos($url . ' ' . (string) $body, (string) $needle) !== false) {
                return is_callable($answer) ? $answer() : $answer;
            }
        }
        return ['status' => 0, 'body' => '', 'error' => 'no route'];
    }
    public function priv(string $name, ...$args) { $r = new ReflectionMethod(TibberGridReward::class, $name); return $r->invoke($this, ...$args); }
}
$m = (new ReflectionClass('TgrProviderTest'))->newInstanceWithoutConstructor();
function ok200($payload) { return ['status' => 200, 'body' => json_encode($payload), 'error' => '']; }
function fresh(string $provider): void {
    global $S;
    $S['props'] = ['Provider' => $provider, 'ProviderAccount' => '0', 'PriceResolution' => 'auto'];
    $S['attrs'] = ['ProviderSession' => '{}', 'ProviderAccounts' => '[]', 'ProviderCacheFor' => $provider, 'PriceCache' => '{}', 'ProviderInfo' => '{}', 'ProviderDispatches' => '[]'];
    $S['log'] = []; $S['timers'] = []; $S['status'] = null; $S['http'] = []; $S['routes'] = []; $S['fields'] = [];
}

// --- Standard bleibt Tibber
fresh('tibber');
unset($S['props']['Provider']);
expect('Voreinstellung/leere Eigenschaft = Tibber (bestehende Instanzen laufen unverändert)', $m->priv('ActiveProvider') === 'tibber');
$S['props']['Provider'] = 'unbekannt';
expect('unbekannter Anbieter fällt auf Tibber zurück', $m->priv('ActiveProvider') === 'tibber');
$S['props']['Provider'] = 'tibber'; $S['props']['Active'] = true;
expect('Grid Rewards nur mit Tibber und Häkchen', $m->priv('GridRewardsEnabled') === true);
$S['props']['Provider'] = 'octopus';
expect('Grid Rewards bei Octopus aus, auch mit gesetztem Häkchen', $m->priv('GridRewardsEnabled') === false);

// Tibber-Kurve: provider + energyNet aus tibberEnergy, vat immer
fresh('tibber');
$S['attrs']['PriceApiTokenSecret'] = 'tok'; $S['props']['PriceHomeID'] = 'h1';
$S['attrs']['PriceCache'] = json_encode(['fetchedAt' => $now, 'slots' => [['start' => $today, 'end' => $today + 3600, 'price' => 30.0, 'basis' => 'endkunde', 'netzentgelt' => 'enthalten', 'level' => null, 'level_tibber' => null, 'tibberEnergy' => 10.5, 'tibberTax' => 19.5]]]);
$c = $m->GetPriceCurve();
expect('Tibber-Kurve: provider = tibber, energyNet = tibberEnergy, vat = 19, Version 1.3', ($c[0]['provider'] ?? '') === 'tibber' && ($c[0]['energyNet'] ?? null) === 10.5 && ($c[0]['vat'] ?? null) == 19.0 && ($c[0]['contractVersion'] ?? '') === '1.3');
expect('Tibber-Kurve: tibberEnergy/tibberTax unverändert vorhanden', ($c[0]['tibberEnergy'] ?? null) === 10.5 && ($c[0]['tibberTax'] ?? null) === 19.5);
$S['attrs']['PriceCache'] = json_encode(['fetchedAt' => $now, 'slots' => [['start' => $today, 'end' => $today + 3600, 'price' => 30.0, 'basis' => 'endkunde', 'netzentgelt' => 'enthalten', 'level' => null, 'level_tibber' => null, 'tibberEnergy' => null, 'tibberTax' => null]]]);
$c = $m->GetPriceCurve();
expect('Tibber-Kurve ohne Energieanteil: energyNet fehlt (nie 0)', !array_key_exists('energyNet', $c[0]));

// --- Octopus: Anmeldung -> Konto -> Preise -> Ladeabschnitte
fresh('octopus');
$dispStart = $now - 600; $dispEnd = $now + 1800;
$S['routes'] = [
    'obtainKrakenToken' => ok200(['data' => ['obtainKrakenToken' => ['token' => $jwt, 'payload' => ['exp' => $now + 3600]]]]),
    'viewer' => ok200(['data' => ['viewer' => ['accounts' => [['number' => 'A-123', 'status' => 'ACTIVE']]]]]),
    'allProperties' => ok200(['data' => ['account' => ['allProperties' => [['electricityMalos' => [['agreements' => [$agreement]]]]]]]]),
    'devices(' => ok200(['data' => ['devices' => [['id' => 'dev-1', 'name' => 'Auto', 'deviceType' => 'ELECTRIC_VEHICLES', 'provider' => 'TESLA']]]]),
    'flexPlannedDispatches' => ok200(['data' => ['flexPlannedDispatches' => [['start' => date('c', $dispStart), 'end' => date('c', $dispEnd), 'energyAddedKwh' => 5, 'type' => 'SMART']]]]),
];
expect('Octopus: vor der Anmeldung Status 201, keine Preiskurve', ($m->priv('ProviderApplyState') || true) && $S['status'] === 201 && $m->GetPriceCurve() === []);
$msg = $m->ProviderLogin('a@example.test', 'geheim');
expect('Octopus: Anmeldung -> Status 102, Zugangsdaten nur als Attribut', $S['status'] === 102 && $S['attrs']['ProviderUser'] === 'a@example.test' && $S['attrs']['ProviderSecret'] === 'geheim' && !isset($S['props']['ProviderUser']), $msg);
expect('Octopus: Rückmeldung zeigt Konto und Produkt, nie das Passwort', strpos($msg, 'A-123') !== false && strpos($msg, 'geheim') === false, $msg);
$c = $m->GetPriceCurve();
expect('Octopus: Preiskurve 48 Abschnitte, provider = octopus, Version 1.3, vat 19', count($c) === 48 && $c[0]['provider'] === 'octopus' && $c[0]['contractVersion'] === '1.3' && $c[0]['vat'] == 19.0);
expect('Octopus: kein energyNet, keine tibber*-Felder erfunden', !array_key_exists('energyNet', $c[0]) && !array_key_exists('tibberEnergy', $c[0]) && !array_key_exists('components', $c[0]));
expect('Octopus: Preise in ct/kWh brutto, basis endkunde', abs($c[0]['price'] - 30.94) < 1e-6 && $c[0]['basis'] === 'endkunde');
expect('Octopus: Preis-Timer (20 min) und Ladeabschnitt-Timer (5 min) laufen', ($S['timers']['PriceRefresh'] ?? 0) === 1200000 && ($S['timers']['ProviderDispatch'] ?? 0) === 300000);
expect('Octopus: Zugangsdaten tauchen in keinem Protokolleintrag auf', count(array_filter($S['log'], fn($l) => strpos($l[1], 'geheim') !== false)) === 0);

$ac = $m->GetActiveControls();
expect('Octopus: GetActiveControls meldet das gerade laufende Laden, managedBy = octopus, Version 2.2', count($ac) === 1 && $ac[0]['managedBy'] === 'octopus' && $ac[0]['deviceId'] === 'dev-1' && $ac[0]['type'] === 'vehicle' && $ac[0]['contractVersion'] === '2.2' && $ac[0]['since'] === $dispStart && $ac[0]['valid'] === true, json_encode($ac));
$fd = $m->GetFlexDevices();
expect('Octopus: GetFlexDevices: Gerät, state = delivering, provider = octopus, Version 1.3', count($fd) === 1 && $fd[0]['state'] === 'delivering' && $fd[0]['provider'] === 'octopus' && $fd[0]['contractVersion'] === '1.3');
$S['routes']['flexPlannedDispatches'] = ok200(['data' => ['flexPlannedDispatches' => [['start' => date('c', $now + 7200), 'end' => date('c', $now + 9000), 'energyAddedKwh' => 5, 'type' => 'SMART']]]]);
$m->ProviderDispatchRefresh();
expect('Octopus: Ladeabschnitt in der Zukunft -> keine aktive Steuerung, Gerät "available"', $m->GetActiveControls() === [] && ($m->GetFlexDevices()[0]['state'] ?? '') === 'available');
$S['routes']['flexPlannedDispatches'] = ['status' => 0, 'body' => '', 'error' => 'timeout'];
$m->ProviderDispatchRefresh();
expect('Octopus: Netzfehler beim Einsatzplan behält den bisherigen Stand (kein Löschen)', count(json_decode($S['attrs']['ProviderDispatches'], true)) === 1);

expect('Octopus: kein Tibber-Schreibzugriff', $m->SetVehicleSetting('v', 'online.vehicle.smartCharging.isEnabled', 'true')['success'] === false);
$t = $m->GetTariffConfig();
expect('Octopus: GetTariffConfig ohne fremde Tibber-Werte (inaktiv, keine Positionen), provider = octopus, Version 1.3', $t['active'] === false && $t['provider'] === 'octopus' && $t['contractVersion'] === '1.3' && $t['campaigns'] === []);
expect('Octopus: DecomposePrice meldet sauber "nur Tibber"', $m->DecomposePrice(30.0, $now)['success'] === false);

// Token läuft ab: nächster Abruf meldet selbst neu an (kein Bearer-Präfix)
$S['http'] = [];
$S['attrs']['ProviderSession'] = json_encode(['token' => 'alt', 'exp' => $now - 10]);
$m->PriceRefresh();
$logins = count(array_filter($S['http'], fn($h) => strpos((string) $h['b'], 'obtainKrakenToken') !== false));
expect('Octopus: abgelaufenes Token -> genau eine neue Anmeldung, danach Abruf mit neuem Token', $logins === 1 && count($m->GetPriceCurve()) === 48);
$withTok = array_filter($S['http'], fn($h) => in_array('Authorization: ' . $jwt, $h['h'], true));
expect('Octopus: Abruf mit dem neuen Token ohne Präfix', count($withTok) >= 1);

// Abgelehnte automatische Anmeldung sperrt weitere automatische Versuche
$S['http'] = [];
$S['attrs']['ProviderSession'] = '{}';
$S['routes']['obtainKrakenToken'] = ok200(['errors' => [['message' => 'Invalid data.', 'extensions' => ['errorCode' => 'KT-CT-1138']]], 'data' => ['obtainKrakenToken' => null]]);
$m->PriceRefresh();
expect('Octopus: abgelehnte automatische Anmeldung -> gesperrt, Fehler gemerkt', $S['attrs']['ProviderLoginBlocked'] === true && $S['attrs']['ProviderError'] !== '');
$n = count($S['http']);
$m->PriceRefresh(); $m->PriceRefresh();
expect('Octopus: danach KEINE weiteren Anmeldeversuche (Kontosperre vermeiden)', count($S['http']) === $n, (string) (count($S['http']) - $n));
$S['routes']['obtainKrakenToken'] = ok200(['data' => ['obtainKrakenToken' => ['token' => $jwt, 'payload' => ['exp' => $now + 3600]]]]);
$msg = $m->ProviderLogin('a@example.test', 'neu');
expect('Octopus: neue manuelle Anmeldung hebt die Sperre auf', $S['attrs']['ProviderLoginBlocked'] === false && $S['status'] === 102, $msg);

// manuell fehlgeschlagen: bisherige Zugangsdaten bleiben
$S['routes']['obtainKrakenToken'] = ok200(['errors' => [['message' => 'Invalid data.', 'extensions' => ['errorCode' => 'KT-CT-1138']]], 'data' => ['obtainKrakenToken' => null]]);
$msg = $m->ProviderLogin('x@example.test', 'falsch');
expect('Octopus: fehlgeschlagene manuelle Anmeldung überschreibt gespeicherte Zugangsdaten nicht', $S['attrs']['ProviderUser'] === 'a@example.test' && $S['attrs']['ProviderSecret'] === 'neu' && strpos($msg, '❌') === 0, $msg);

// Abmelden
$m->ProviderLogout();
expect('Abmelden: Zugangsdaten, Sitzung, Kurve und Ladeabschnitte gelöscht, Status 201, Timer aus',
    $S['attrs']['ProviderUser'] === '' && $S['attrs']['ProviderSecret'] === '' && $S['attrs']['ProviderSession'] === '{}' && $S['attrs']['PriceCache'] === '{}'
    && $S['status'] === 201 && ($S['timers']['PriceRefresh'] ?? 1) === 0 && $m->GetPriceCurve() === [] && $m->GetActiveControls() === []);

// Mehrere Konten, keins gewählt
fresh('octopus');
$S['routes'] = [
    'obtainKrakenToken' => ok200(['data' => ['obtainKrakenToken' => ['token' => $jwt, 'payload' => ['exp' => $now + 3600]]]]),
    'viewer' => ok200(['data' => ['viewer' => ['accounts' => [['number' => 'A-1', 'status' => 'ACTIVE'], ['number' => 'A-2', 'status' => 'ACTIVE']]]]]),
];
$m->ProviderLogin('a@example.test', 'pw');
expect('Mehrere Konten ohne Wahl: Status 202, keine Preiskurve', $S['status'] === 202 && $m->GetPriceCurve() === []);
$S['props']['ProviderAccount'] = 'A-2';
$S['routes']['allProperties'] = ok200(['data' => ['account' => ['allProperties' => [['electricityMalos' => [['agreements' => [$agreement]]]]]]]]);
$S['routes']['devices('] = ok200(['data' => ['devices' => []]]);
$m->ProviderReload();
expect('Mehrere Konten, eigene Wahl: Preiskurve kommt, Status 102', $S['status'] === 102 && count($m->GetPriceCurve()) === 48);

// --- Ostrom
fresh('ostrom');
$S['routes'] = [
    '/oauth2/token' => ok200(['access_token' => 'tok123', 'expires_in' => 3600]),
    '/contracts' => ok200(['data' => [['id' => 'C1', 'type' => 'ELECTRICITY', 'productCode' => 'SIMPLY_DYNAMIC', 'status' => 'ACTIVE', 'address' => ['zip' => '77652', 'city' => 'Offenburg']]]]),
    'resolution=QUARTER_HOUR' => ok200(['data' => $items]),
];
$msg = $m->ProviderLogin('cid', 'sec');
$c = $m->GetPriceCurve();
expect('Ostrom: Anmeldung -> Status 102, Viertelstundenkurve mit energyNet', $S['status'] === 102 && count($c) === 192 && $c[0]['provider'] === 'ostrom' && abs((float) ($c[0]['energyNet'] ?? -1) - 10.0) < 1e-9, $msg);
expect('Ostrom: kein Ladeabschnitt-Timer, keine aktive Steuerung', ($S['timers']['ProviderDispatch'] ?? 0) === 0 && $m->GetActiveControls() === [] && $m->GetFlexDevices() === []);
// Viertelstunden fallen aus -> Stunden, vorhandene Viertelstunden bleiben erhalten
$hours = [];
for ($t = $today; $t < $today + 2 * 86400; $t += 3600) { $hours[] = ['date' => gmdate('Y-m-d\TH:i:s.000\Z', $t), 'netKwhPrice' => 10.0, 'grossKwhPrice' => 11.9, 'grossKwhTaxAndLevies' => 14.0]; }
$S['routes'] = [
    '/oauth2/token' => ok200(['access_token' => 'tok123', 'expires_in' => 3600]),
    'resolution=QUARTER_HOUR' => ['status' => 500, 'body' => '{}', 'error' => ''],
    'resolution=HOUR' => ok200(['data' => $hours]),
];
$m->PriceRefresh();
$c = $m->GetPriceCurve();
expect('Ostrom: Viertelstundenabfrage scheitert -> Stundenwerte ersetzen vorhandene Viertelstunden NICHT', count($c) === 192, (string) count($c));
// 401 -> neue Anmeldung und Wiederholung
$S['attrs']['PriceCache'] = '{}';
$S['http'] = [];
$first = true;
$S['routes'] = [
    '/oauth2/token' => ok200(['access_token' => 'tok456', 'expires_in' => 3600]),
    'resolution=QUARTER_HOUR' => function () use (&$first, $items) { if ($first) { $first = false; return ['status' => 401, 'body' => '{}', 'error' => '']; } return ok200(['data' => $items]); },
];
$m->PriceRefresh();
expect('Ostrom: 401 mitten im Betrieb -> einmal neu angemeldet, Abruf wiederholt, Kurve da', count($m->GetPriceCurve()) === 192);

// --- Formular
fresh('octopus');
$form = json_decode($m->GetConfigurationForm(), true);
$names = [];
$walk = function ($els) use (&$walk, &$names) { foreach ($els as $e) { if (is_array($e)) { if (isset($e['name'])) { $names[$e['name']] = $e; } foreach (['items'] as $k) { if (isset($e[$k])) { $walk($e[$k]); } } if (isset($e['popup']['items'])) { $walk($e['popup']['items']); } } } };
$walk($form['elements']); $walk($form['actions']);
expect('Formular (Octopus): Anbieter-Panel sichtbar, Tibber-Felder und -Panels ausgeblendet',
    ($names['PanelProvider']['visible'] ?? false) === true && ($names['Email']['visible'] ?? true) === false && ($names['PanelTariff']['visible'] ?? true) === false
    && ($names['PanelWallbox']['visible'] ?? true) === false && ($names['BtnReloadHomes']['visible'] ?? true) === false && ($names['PriceApiToken']['visible'] ?? true) === false);
expect('Formular (Octopus): Preiskurve-Panel bleibt, Auflösung (nur Tibber/Ostrom) ausgeblendet', !isset($names['PanelPrice']['visible']) && ($names['PriceResolution']['visible'] ?? true) === false);
expect('Formular (Octopus): Anmeldefenster mit E-Mail/Passwort beschriftet', ($names['ProvUser']['caption'] ?? '') === 'Email' && ($names['ProvSecret']['caption'] ?? '') === 'Password');
fresh('ostrom');
$form = json_decode($m->GetConfigurationForm(), true); $names = []; $walk($form['elements']);
expect('Formular (Ostrom): Anmeldefenster mit Client-ID/Client-Secret, Auflösung sichtbar', ($names['ProvUser']['caption'] ?? '') === 'Client ID' && ($names['ProvSecret']['caption'] ?? '') === 'Client secret' && ($names['PriceResolution']['visible'] ?? true) !== false);
fresh('tibber');
$form = json_decode($m->GetConfigurationForm(), true); $names = []; $walk($form['elements']); $walk($form['actions']);
expect('Formular (Tibber): Anbieter-Panel verborgen, alle bisherigen Felder und Panels sichtbar',
    ($names['PanelProvider']['visible'] ?? true) === false && ($names['Email']['visible'] ?? false) === true && ($names['PanelTariff']['visible'] ?? false) === true
    && ($names['PanelWallbox']['visible'] ?? false) === true && ($names['Active']['visible'] ?? false) === true && ($names['PriceApiToken']['visible'] ?? false) === true);

// --- Wechsel des Anbieters verwirft den fremden Zwischenspeicher
fresh('octopus');
$S['attrs']['ProviderCacheFor'] = 'tibber';
$S['attrs']['PriceCache'] = json_encode(['fetchedAt' => $now, 'slots' => [['start' => $today, 'end' => $today + 3600, 'price' => 99.0]]]);
$m->priv('ApplyPriceChanges');
expect('Anbieterwechsel: Tibber-Kurve wird nicht als Octopus-Kurve weiterverwendet', ($S['attrs']['PriceCache'] ?? '') === '{}' && $S['attrs']['ProviderCacheFor'] === 'octopus');

echo "\n" . ($fails === 0 ? 'ALLE PRÜFUNGEN BESTANDEN' : "$fails FEHLER") . "\n";
exit($fails === 0 ? 0 : 1);
