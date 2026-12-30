<?php
declare(strict_types=1);

// Prüfstand "Einrichtungsassistent und Anmeldefenster" (seit 2.16.0). Lädt das ECHTE module.php samt
// libs/SetupAssistant.php; Netzwerk und Symcon sind Stubs. Er belegt die eigene Logik (Seitenskripte,
// Entwurf, Übernahme), NICHT das Verhalten der Symcon-Konsole - das braucht eine Testinstanz.
// Aufruf: php .tools/test-assistant.php (0 = alles bestanden)

date_default_timezone_set('Europe/Berlin');
const KL_MESSAGE = 10201;
const KL_WARNING = 10204;
const KR_READY = 10103;
const VARIABLETYPE_BOOLEAN = 0; const VARIABLETYPE_INTEGER = 1; const VARIABLETYPE_FLOAT = 2; const VARIABLETYPE_STRING = 3;

$S = [];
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
    public function WriteAttributeFloat($n, $v) { global $S; $S['attrs'][$n] = $v; }
    public function Translate($t) { return $t; }
    public function SendDebug($a, $b, $c) {}
    public function LogMessage($m, $k) {}
    public function SetTimerInterval($n, $ms) { global $S; $S['timers'][$n] = $ms; }
    public function SetStatus($c) { global $S; $S['status'] = $c; }
    public function UpdateFormField($f, $p, $v) { global $S; $S['fields'][$f][$p] = $v; }
    public function MaintainVariable($ident, $name, $type, $profile, $pos, $keep) {}
    public function SetValue($i, $v) { global $S; $S['vars'][$i] = $v; }
    public function GetValue($i) { global $S; return $S['vars'][$i] ?? null; }
    public function GetIDForIdent($i) { return 1; }
    public function RegisterMessage($a, $b) {}
    public function UnregisterMessage($a, $b) {}
    public function EnableAction($i) {}
    public function ReloadForm() {}
}
$selfWrites = 0;
function IPS_SetProperty($id, $n, $v) { global $selfWrites; $selfWrites++; }
function IPS_ApplyChanges($id) { global $selfWrites; $selfWrites++; }
function IPS_GetKernelVersion() { global $S; return $S['kernel']; }
function IPS_GetObjectIDByIdent($ident, $id) { return false; }
function IPS_GetInstance($id) { global $S; return ['InstanceStatus' => $S['status'], 'ConnectionID' => 0]; }
function IPS_InstanceExists($id) { return true; }
function IPS_GetKernelRunlevel() { return KR_READY; }
function IPS_VariableProfileExists($n) { return true; }
function IPS_CreateVariableProfile(...$a) {}
function IPS_SetVariableProfileAssociation(...$a) {}
function IPS_SetVariableProfileDigits(...$a) {}
function IPS_SetVariableProfileText(...$a) {}
function IPS_SetVariableProfileIcon(...$a) {}
function IPS_SetVariableProfileValues(...$a) {}
function IPS_VariableExists($id) { return false; }
function IPS_ObjectExists($id) { return false; }
function IPS_GetInstanceListByModuleID($g) { return []; }

require __DIR__ . '/../TibberGridReward/module.php';

class TgrAssistantTest extends TibberGridReward {
    protected function HttpPost(string $url, string $body, bool $auth, ?string $token = null): ?array {
        global $S;
        $S['calls'][] = ['u' => $url, 'b' => $body, 't' => $token];
        foreach ($S['tibber'] as $needle => $answer) {
            if (strpos($url . ' ' . $body . ' ' . (string) $token, (string) $needle) !== false) {
                return $answer;
            }
        }
        return null;
    }
    protected function ProviderHttp(string $method, string $url, array $headers, ?string $body): array {
        global $S;
        foreach ($S['routes'] as $needle => $answer) {
            if (strpos($url . ' ' . (string) $body, (string) $needle) !== false) {
                return $answer;
            }
        }
        return ['status' => 0, 'body' => '', 'error' => 'no route'];
    }
    public function priv(string $name, ...$args) { $r = new ReflectionMethod(TibberGridReward::class, $name); return $r->invoke($this, ...$args); }
}
$m = (new ReflectionClass('TgrAssistantTest'))->newInstanceWithoutConstructor();

$fails = 0;
function expect(string $label, bool $ok, string $detail = ''): void {
    global $fails;
    echo ($ok ? 'OK    ' : 'FEHLER') . " $label" . (($detail !== '' && !$ok) ? "\n        -> $detail" : '') . "\n";
    if (!$ok) { $fails++; }
}
function fresh(): void {
    global $S;
    $S = ['props' => ['Provider' => 'tibber', 'Home_ID' => '0', 'PriceHomeID' => '0', 'ProviderAccount' => '0', 'PriceResolution' => 'auto'],
        'attrs' => ['AssistantDraft' => '{}'], 'timers' => [], 'fields' => [], 'vars' => [], 'status' => 104, 'kernel' => '9.1', 'calls' => [], 'tibber' => [], 'routes' => []];
}
function secrets(): array {
    global $S;
    return array_map(fn($k) => (string) ($S['attrs'][$k] ?? ''), ['PasswordSecret', 'PriceApiTokenSecret', 'JWT', 'ProviderUser', 'ProviderSecret']);
}
function captions(array $items): string {
    return implode(' | ', array_map(fn($i) => (string) ($i['caption'] ?? ''), $items));
}
$jwt = 'x.' . rtrim(strtr(base64_encode(json_encode(['exp' => time() + 3600])), '+/', '-_'), '=') . '.y';
function tibberRoutes(string $jwt, int $priceHomes = 2): array {
    $homes = [];
    for ($i = 1; $i <= $priceHomes; $i++) {
        $homes[] = ['id' => "p$i", 'appNickname' => "Preis $i", 'address' => ['address1' => 'x']];
    }
    return [
        'login.credentials' => ['token' => $jwt],
        'me { homes' => ['data' => ['me' => ['homes' => [['id' => 'g1', 'title' => 'Haus'], ['id' => 'g2', 'title' => 'Garage']]]]],
        'viewer { homes' => ['data' => ['viewer' => ['homes' => $homes]]],
        'priceInfo' => ['data' => ['viewer' => ['home' => ['currentSubscription' => ['priceInfo' => [
            'today' => [['total' => 0.3, 'startsAt' => date('c', strtotime('today')), 'level' => 'NORMAL', 'energy' => 0.1, 'tax' => 0.2]],
            'tomorrow' => [],
        ]]]]]],
    ];
}

echo "== Formular und Seitenskripte\n";
fresh();
$form = $m->priv('AssistantForm');
$pages = array_column($form['popup']['pages'], null, 'name');
expect('Seitennamen sind eindeutig', count($pages) === count($form['popup']['pages']));
expect('Neue Instanz: öffnet sich von selbst', $form['visible'] === true);
$targets = [];
$bad = [];
foreach ($pages as $name => $page) {
    if (is_string($page['nextPage'])) {
        preg_match_all('/"([a-z]+)"/', (string) strstr($page['nextPage'], 'return'), $mm);
        $targets = array_merge($targets, array_diff($mm[1], ['tibber']));
    }
    $items = is_array($page['items']) ? $page['items'] : [];
    $names = array_filter(array_column($items, 'name'));
    foreach (['validate', 'onConfirm', 'nextPage', 'items'] as $key) {
        if (!is_string($page[$key] ?? null)) {
            continue;
        }
        if (preg_match('/TIBBERGR_(\w+)\((.*)\);/', $page[$key], $c)) {
            $ref = new ReflectionMethod(TibberGridReward::class, $c[1]);
            // Argumente auf oberster Ebene zählen (isset(...) ? ... : "" enthält keine Kommas)
            $args = count(explode(',', $c[2])) - 1; // ohne $id
            if (!$ref->isPublic() || $args !== $ref->getNumberOfParameters() || $ref->getNumberOfRequiredParameters() !== $args) {
                $bad[] = "$name/$key: {$c[1]} mit $args Argumenten";
            }
        }
        preg_match_all('/\$(Wiz\w+)/', $page[$key], $v);
        foreach ($v[1] as $var) {
            if (is_array($page['items']) && !in_array($var, $names, true)) {
                $bad[] = "$name/$key: \$$var ist kein Feld dieser Seite";
            }
        }
    }
}
expect('Jeder Aufruf passt zur Methode (öffentlich, alle Parameter, keine Vorgabewerte), Felder gehören zur Seite', $bad === [], implode('; ', $bad));
expect('Jede genannte Folgeseite gibt es', array_diff($targets, array_keys($pages)) === [] && isset($pages['octopus'], $pages['ostrom']), implode(',', $targets));
$S['kernel'] = '9.0';
expect('Unter Symcon 9.1 kein Assistent', $m->priv('AssistantAvailable') === false);
$S['kernel'] = '9.1';
expect('Ab Symcon 9.1 verfügbar', $m->priv('AssistantAvailable') === true);

echo "== Tibber: neue Instanz\n";
fresh(); $S['tibber'] = tibberRoutes($jwt);
$m->AssistantSetProvider('tibber');
$S['tibber'] = [];
expect('Ohne Verbindung: Meldung statt Weiter', $m->AssistantCheckToken('tok') !== '');
$S['tibber'] = tibberRoutes($jwt);
expect('Leerer Schlüssel ist erlaubt (freiwillig)', $m->AssistantCheckToken('') === '');
expect('Gültiger Schlüssel wird angenommen', $m->AssistantCheckToken(' tok-1 ') === '');
expect('Grid Rewards überspringen ist erlaubt', $m->AssistantCheckApp('', '') === '');
expect('E-Mail ohne Passwort: Hinweis', $m->AssistantCheckApp('a@example.test', '') !== '');
expect('App-Anmeldung wird angenommen', $m->AssistantCheckApp('a@example.test', 'pw') === '');
expect('Bis hierher ist nichts gespeichert', secrets() === ['', '', '', '', ''], json_encode(secrets()));
$homeItems = $m->AssistantPage('zuhause');
expect('Zwei Zuhause je Zugang: zwei Auswahllisten', array_column($homeItems, 'name') === ['WizPriceHome', 'WizGridHome']);
$m->AssistantSetHomes('p2', 'g2');
$sum = captions($m->AssistantPage('fertig'));
expect('Abschlussseite: Preiskurve probeweise geladen, Grid Rewards angemeldet', str_contains($sum, 'price periods loaded') && str_contains($sum, 'successful'), $sum);
$msg = $m->AssistantApply();
expect('OK füllt E-Mail, Aktiv und beide Zuhause ins Formular, den unveränderten Anbieter nicht',
    !isset($S['fields']['Provider']['value']) && ($S['fields']['Email']['value'] ?? '') === 'a@example.test' && ($S['fields']['Active']['value'] ?? null) === true
    && ($S['fields']['PriceHomeID']['value'] ?? '') === 'p2' && ($S['fields']['Home_ID']['value'] ?? '') === 'g2', json_encode($S['fields']));
expect('Auswahllisten werden mitgegeben', str_contains($S['fields']['Home_ID']['options'] ?? '', 'Garage') && str_contains($S['fields']['PriceHomeID']['options'] ?? '', 'Preis 2'));
expect('Meldung nennt die Werte zum Nachprüfen', str_contains($msg, 'Preis 2') && str_contains($msg, 'Garage'), $msg);
expect('Vor "Übernehmen" noch keine Zugangsdaten gespeichert', secrets() === ['', '', '', '', ''], json_encode(secrets()));
$S['props'] = array_merge($S['props'], ['Email' => 'a@example.test', 'Active' => true, 'PriceHomeID' => 'p2', 'Home_ID' => 'g2']);
$m->priv('AssistantAdopt');
expect('Mit "Übernehmen" werden Schlüssel, Passwort und Zuhause-Listen übernommen',
    secrets() === ['pw', 'tok-1', $jwt, '', ''] && str_contains($S['attrs']['Homes'], 'g2') && str_contains($S['attrs']['PriceHomes'], 'p2') && $S['attrs']['PriceHomesToken'] === md5('tok-1'), json_encode(secrets()));
expect('Entwurf ist danach leer', $S['attrs']['AssistantDraft'] === '{}');
expect('Danach öffnet er sich nicht mehr von selbst', $m->priv('AssistantSetupNeeded') === false);

echo "== Abbrechen und unpassende Einstellungen\n";
fresh(); $S['tibber'] = tibberRoutes($jwt);
$m->AssistantSetProvider('tibber'); $m->AssistantCheckToken('tok-1'); $m->AssistantCheckApp('a@example.test', 'pw');
$m->priv('AssistantAdopt');
expect('Abgebrochen (nicht mit OK bestätigt): nichts übernommen, Entwurf verworfen', secrets() === ['', '', '', '', ''] && $S['attrs']['AssistantDraft'] === '{}');
$m->AssistantSetProvider('tibber'); $m->AssistantCheckApp('a@example.test', 'pw'); $m->AssistantApply();
$S['props']['Email'] = 'b@example.test';
$m->priv('AssistantAdopt');
expect('Andere E-Mail gespeichert als angemeldet: Passwort nicht übernommen', secrets()[0] === '');
fresh(); $S['tibber'] = tibberRoutes($jwt);
$m->AssistantSetProvider('tibber'); $m->AssistantCheckToken('tok-1'); $m->AssistantApply();
$S['props']['Provider'] = 'octopus';
$m->priv('AssistantAdopt');
expect('Anderer Anbieter gespeichert als eingerichtet: nichts übernommen', secrets() === ['', '', '', '', '']);
fresh();
$m->AssistantSetProvider('tibber'); $m->AssistantApply();
expect('Alles übersprungen und mit OK beendet: öffnet sich nicht erneut', $m->priv('AssistantSetupNeeded') === false);

echo "== Nur ein neuer Zugangsschlüssel (keine Einstellung ändert sich)\n";
fresh(); $S['tibber'] = tibberRoutes($jwt, 1);
$m->AssistantSetProvider('tibber'); $m->AssistantCheckToken('tok-9');
$msg = $m->AssistantApply();
expect('Sofort gespeichert, Formular bleibt unberührt, Preiskurve geladen',
    secrets()[1] === 'tok-9' && !isset($S['fields']['Provider']['value']) && str_contains($S['attrs']['PriceCache'] ?? '', '"slots"'), $msg . ' ' . ($S['attrs']['PriceCache'] ?? ''));

echo "== Octopus\n";
fresh();
$S['routes'] = [
    'obtainKrakenToken' => ['status' => 200, 'body' => json_encode(['data' => ['obtainKrakenToken' => ['token' => $jwt, 'payload' => ['exp' => time() + 3600]]]]), 'error' => ''],
    'viewer' => ['status' => 200, 'body' => json_encode(['data' => ['viewer' => ['accounts' => [['number' => 'A-1', 'status' => 'ACTIVE'], ['number' => 'A-2', 'status' => 'ACTIVE']]]]]), 'error' => ''],
];
$m->AssistantSetProvider('octopus');
expect('Leere Felder ohne gespeicherten Zugang: Hinweis', $m->AssistantCheckProvider('octopus', '', '') !== '');
expect('Anmeldung und Konten', $m->AssistantCheckProvider('octopus', 'a@example.test', 'pw') === '');
expect('Zwei Konten: Auswahlliste', ($m->AssistantPage('konto')[0]['name'] ?? '') === 'WizAccount');
$m->AssistantSetAccount('A-2');
$m->AssistantApply();
expect('OK füllt Anbieter und Konto ins Formular, noch nichts gespeichert',
    ($S['fields']['Provider']['value'] ?? '') === 'octopus' && ($S['fields']['ProviderAccount']['value'] ?? '') === 'A-2' && secrets() === ['', '', '', '', ''], json_encode($S['fields']));
$S['props']['Provider'] = 'octopus'; $S['props']['ProviderAccount'] = 'A-2';
$m->priv('AssistantAdopt');
expect('Mit "Übernehmen" sind Zugang und Konten gespeichert', secrets() === ['', '', '', 'a@example.test', 'pw'] && str_contains($S['attrs']['ProviderAccounts'], 'A-2'));

echo "== Konfigurationsformular\n";
fresh(); $S['tibber'] = tibberRoutes($jwt);
$m->AppLogin('a@example.test', 'pw'); $m->priv('AssistantForm');
$S['props']['Email'] = 'a@example.test'; $m->priv('AssistantAdopt');
expect('Formular neu geladen vor "Übernehmen": bestätigter Zugang geht nicht verloren', secrets()[0] === 'pw');
fresh(); $S['props']['Email'] = 'a@example.test';
$S['attrs']['SeenNews'] = ''; $S['attrs']['PurposeIntroGone'] = false;
$cf = json_decode($m->GetConfigurationForm(), true);
$names = array_map(fn($e) => (string) ($e['name'] ?? ''), $cf['elements']); // gleiche Positionen wie die Elemente
$pos = array_search('Provider', $names, true);
expect('Ab 9.1: Schaltfläche direkt vor der Anbieterwahl, Popup am Ende', $pos > 0
    && ($cf['elements'][$pos - 1]['onClick'] ?? '') === 'TIBBERGR_AssistantOpen($id);' && ($cf['elements'][count($cf['elements']) - 1]['name'] ?? '') === 'AssistantPopup');
$row = $cf['elements'][array_search('AppLoginRow', $names, true)];
expect('Anmeldefenster: E-Mail vorbelegt, kein Passwort im Formular', ($row['items'][0]['popup']['items'][1]['value'] ?? '') === 'a@example.test'
    && !in_array('Password', $names, true));
$probe = static fn(array $f) => array_column($f['actions'], 'visible', 'name')['BtnProbeBattery'] ?? null;
expect('Speicherprüfung: ohne gemeldeten Speicher keine Schaltfläche', $probe($cf) === false);
$S['attrs']['LastRealStatus'] = json_encode(['flexDevices' => [['__typename' => 'GridRewardBattery', 'batteryId' => 'b1']]]);
expect('Speicherprüfung: mit gemeldetem Speicher sichtbar', $probe(json_decode($m->GetConfigurationForm(), true)) === true);
$S['kernel'] = '9.0';
$cf = json_decode($m->GetConfigurationForm(), true);
expect('Unter 9.1: weder Schaltfläche noch Popup', !in_array('AssistantPopup', array_column($cf['elements'], 'name'), true)
    && !str_contains(json_encode($cf), 'AssistantOpen'));

echo "== Anmeldefenster im Formular\n";
fresh(); $S['tibber'] = tibberRoutes($jwt);
expect('App: leere Felder abgelehnt', str_contains($m->AppLogin('', ''), 'fill in'));
$msg = $m->AppLogin('a@example.test', 'pw');
expect('App, neue E-Mail: ins Formular, erst "Übernehmen" speichert', ($S['fields']['Email']['value'] ?? '') === 'a@example.test' && secrets()[0] === '', $msg);
$S['props']['Email'] = 'a@example.test';
$m->priv('AssistantAdopt');
expect('App: nach "Übernehmen" gespeichert', secrets()[0] === 'pw');
$S['fields'] = [];
$msg = $m->AppLogin('a@example.test', 'pw2');
expect('App, gleiche E-Mail: sofort gespeichert', secrets()[0] === 'pw2' && !isset($S['fields']['Email']), $msg);
$S['tibber'] = [];
expect('App: abgelehnt lässt den alten Zugang stehen', str_contains($m->AppLogin('a@example.test', 'falsch'), 'Login failed') && secrets()[0] === 'pw2');
expect('Schlüssel: abgelehnt wird nicht gespeichert', $m->SetPriceToken('tok') !== '' && secrets()[1] === '');
$S['tibber'] = tibberRoutes($jwt);
$msg = $m->SetPriceToken(' tok-2 ');
expect('Schlüssel: geprüft, gesäubert gespeichert', secrets()[1] === 'tok-2' && str_contains($msg, '2 home(s)'), $msg);
$S['props']['Provider'] = 'ostrom';
expect('Tibber-Anmeldefenster bei anderem Anbieter gesperrt', str_contains($m->AppLogin('a@example.test', 'pw'), 'First choose Tibber') && str_contains($m->SetPriceToken('t'), 'First choose Tibber'));

expect('Kein IPS_SetProperty/IPS_ApplyChanges auf die eigene Instanz', $selfWrites === 0, (string) $selfWrites);

echo "\n" . ($fails === 0 ? 'ALLE PRÜFUNGEN BESTANDEN' : "$fails FEHLER") . "\n";
exit($fails === 0 ? 0 : 1);
