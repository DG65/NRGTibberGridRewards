<?php
declare(strict_types=1);

// Prüfstand "Preis-Zuhause-Liste" (seit 2.13.1): abgelehnter Zugangsschlüssel, Verbindungsfehler, leere
// Liste und Erfolg werden unterschieden, eine gute Liste desselben Schlüssels bleibt bei Fehlern stehen,
// Leerzeichen im Schlüssel werden entfernt. Lädt das ECHTE module.php, die HTTP-Anfrage ist ein Stub.
// Aufruf: php .tools/test-price-homes.php (0 = alles bestanden)

$S = ['props' => [], 'attrs' => [], 'timers' => [], 'fields' => [], 'response' => null, 'httpError' => '', 'calls' => []];
class IPSModule {
    public $InstanceID = 99;
    public function __construct($id = 99) {}
    public function ReadPropertyString($n) { global $S; return $S['props'][$n] ?? ''; }
    public function ReadPropertyBoolean($n) { global $S; return $S['props'][$n] ?? false; }
    public function ReadAttributeString($n) { global $S; return $S['attrs'][$n] ?? ''; }
    public function ReadAttributeInteger($n) { global $S; return $S['attrs'][$n] ?? 0; }
    public function WriteAttributeString($n, $v) { global $S; $S['attrs'][$n] = $v; }
    public function Translate($t) { return $t; }
    public function SendDebug($a, $b, $c) {}
    public function UpdateFormField($n, $k, $v) { global $S; $S['fields'][$n][$k] = $v; }
    public function ReloadForm() {}
}
function IPS_SetProperty($id, $n, $v) { global $S; $S['props'][$n] = $v; }
function IPS_ApplyChanges($id) {}

require __DIR__ . '/../TibberGridReward/module.php';

/** Ersetzt nur die Netzwerkanfrage. */
class TgrPriceTest extends TibberGridReward {
    protected function HttpPost(string $url, string $body, bool $auth, ?string $token = null): ?array {
        global $S;
        $S['calls'][] = $token;
        $this->lastHttpError = $S['httpError'];
        return $S['response'];
    }
    public function call(string $method) { $r = new ReflectionMethod(TibberGridReward::class, $method); return $r->invoke($this); }
}
$m = (new ReflectionClass('TgrPriceTest'))->newInstanceWithoutConstructor();

$fails = 0;
function expect(string $label, bool $ok, string $detail = ''): void {
    global $fails;
    echo ($ok ? 'OK    ' : 'FEHLER') . " $label" . (($detail !== '' && !$ok) ? "\n        -> $detail" : '') . "\n";
    if (!$ok) { $fails++; }
}
function fresh(string $token = 'tok-1'): void {
    global $S;
    $S['props'] = []; $S['attrs'] = ['PriceApiTokenSecret' => $token]; $S['fields'] = []; $S['calls'] = []; $S['httpError'] = ''; $S['response'] = null;
}
$one = ['data' => ['viewer' => ['homes' => [['id' => 'h1', 'appNickname' => 'Haus', 'address' => ['address1' => 'x']]]]]];
$rejected = ['errors' => [['message' => 'invalid token', 'extensions' => ['code' => 'UNAUTHENTICATED']]], 'data' => null];

// 1) Erfolg
fresh(); $S['response'] = $one;
$msg = $m->UpdatePriceHomes();
expect('Erfolg: Meldung nennt 1 Zuhause, Liste gespeichert, kein Fehler', str_contains($msg, '1 home(s) found') && ($S['attrs']['PriceHomesError'] ?? 'x') === '' && str_contains($S['attrs']['PriceHomes'], 'h1'), $msg);
expect('Erfolg: Token-Merker gesetzt', ($S['attrs']['PriceHomesToken'] ?? '') === md5('tok-1'));

// 2) Abgelehnter Token: Klartext, gute Liste desselben Tokens bleibt
$S['response'] = $rejected;
$msg = $m->UpdatePriceHomes();
expect('Abgelehnt: Meldung nennt Ablehnung und Tibbers Text', str_contains($msg, 'rejects the access token') && str_contains($msg, 'invalid token'), $msg);
expect('Abgelehnt: gute Liste desselben Tokens bleibt erhalten', str_contains($S['attrs']['PriceHomes'], 'h1'));
$line = $m->call('PriceHomeFieldState');
expect('Abgelehnt: Formularzeile zeigt den Fehler, Feld bleibt sichtbar', str_contains($line[0], 'Loading the home list failed') && $line[1] === false, $line[0]);

// 3) Neuer Token wird abgelehnt: alte Liste (anderer Zugang) wird verworfen, Token nicht als abgefragt gemerkt
$S['attrs']['PriceApiTokenSecret'] = 'tok-2';
$m->call('FetchPriceHomes');
expect('Neuer Token abgelehnt: alte Liste verworfen', ($S['attrs']['PriceHomes'] ?? 'x') === '');
expect('Neuer Token abgelehnt: Token nicht gemerkt (nächstes Übernehmen versucht erneut)', ($S['attrs']['PriceHomesToken'] ?? 'x') === '');

// 4) Verbindungsfehler
fresh(); $S['response'] = null; $S['httpError'] = 'cURL: Could not resolve host';
$msg = $m->UpdatePriceHomes();
expect('Verbindungsfehler: eigene Meldung mit Grund', str_contains($msg, 'No connection to Tibber') && str_contains($msg, 'Could not resolve host'), $msg);
$S['httpError'] = 'HTTP 503';
$msg = $m->UpdatePriceHomes();
expect('HTTP-Fehler: Statuscode in der Meldung', str_contains($msg, 'HTTP 503'), $msg);

// 5) Leere Liste
fresh(); $S['response'] = ['data' => ['viewer' => ['homes' => []]]];
$msg = $m->UpdatePriceHomes();
expect('Leere Liste: "gültig, aber kein Zuhause"', str_contains($msg, 'valid, but Tibber returns no home'), $msg);

// 6) Sonstiger GraphQL-Fehler und unerwartete Antwort
fresh(); $S['response'] = ['errors' => [['message' => 'something else', 'extensions' => ['code' => 'OTHER']]]];
$msg = $m->UpdatePriceHomes();
expect('Anderer Fehler: Tibbers Meldung', str_contains($msg, 'Tibber reports an error') && str_contains($msg, 'something else'), $msg);
fresh(); $S['response'] = ['unexpected' => true];
expect('Unerwartete Antwort: eigene Meldung', str_contains($m->UpdatePriceHomes(), 'Unexpected answer'));

// 7) Fehler verschwindet nach Erfolg
$S['response'] = $one; $m->UpdatePriceHomes();
$line = $m->call('PriceHomeFieldState');
expect('Nach Erfolg: Fehlerzeile weg, einziges Zuhause automatisch', ($S['attrs']['PriceHomesError'] ?? 'x') === '' && str_contains($line[0], 'automatic') && $line[1] === true, $line[0]);

// 8) Leerzeichen
fresh("  tok-3 \n"); $S['response'] = $one; $m->UpdatePriceHomes();
expect('Leerzeichen/Zeilenumbruch werden vor der Anfrage entfernt', $S['calls'] === ['tok-3'], json_encode($S['calls']));
fresh('alt'); $S['props']['PriceApiToken'] = "  neu-4  ";
$m->call('AdoptCredentialProperties');
expect('Alt-Eigenschaft: gesäubert ins Attribut übernommen, Eigenschaft bleibt unverändert', ($S['attrs']['PriceApiTokenSecret'] ?? '') === 'neu-4' && $S['props']['PriceApiToken'] === "  neu-4  ");
$S['attrs']['PriceApiTokenSecret'] = 'spaeter';
$m->call('AdoptCredentialProperties');
expect('Alt-Eigenschaft: derselbe alte Wert überschreibt eine spätere Anmeldung nicht', $S['attrs']['PriceApiTokenSecret'] === 'spaeter');
fresh('alt'); $S['props']['PriceApiToken'] = '    ';
$m->call('AdoptCredentialProperties');
expect('Reine Leereingabe überschreibt den gespeicherten Schlüssel nicht', ($S['attrs']['PriceApiTokenSecret'] ?? '') === 'alt');

echo "\n" . ($fails === 0 ? 'ALLE PRÜFUNGEN BESTANDEN' : "$fails FEHLER") . "\n";
exit($fails === 0 ? 0 : 1);
