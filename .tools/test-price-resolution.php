<?php
declare(strict_types=1);

// Prüfstand "Preisauflösung" (seit 2.14.1): Scheitert bei "auto" die Viertelstunden-Abfrage, ersetzt die
// stündliche Ausweichantwort keine vorhandenen Viertelstunden (Live-Fall 08.12.2026, 00:02 Uhr).
// Lädt das ECHTE module.php; nur die HTTP-Anfrage ist ein Stub. Aufruf: php .tools/test-price-resolution.php

date_default_timezone_set('Europe/Berlin');
const KL_MESSAGE = 10201;
const KL_WARNING = 10204;

$S = ['props' => [], 'attrs' => [], 'log' => [], 'quarter' => null, 'hourly' => null, 'queries' => []];
class IPSModule {
    public $InstanceID = 99;
    public function __construct($id = 99) {}
    public function ReadPropertyString($n) { global $S; return $S['props'][$n] ?? ''; }
    public function ReadPropertyBoolean($n) { global $S; return $S['props'][$n] ?? false; }
    public function ReadAttributeString($n) { global $S; return $S['attrs'][$n] ?? ''; }
    public function ReadAttributeInteger($n) { global $S; return $S['attrs'][$n] ?? 0; }
    public function ReadAttributeBoolean($n) { global $S; return $S['attrs'][$n] ?? false; }
    public function WriteAttributeString($n, $v) { global $S; $S['attrs'][$n] = $v; }
    public function WriteAttributeBoolean($n, $v) { global $S; $S['attrs'][$n] = $v; }
    public function Translate($t) { return $t; }
    public function SendDebug($a, $b, $c) {}
    public function LogMessage($m, $k) { global $S; $S['log'][] = [$k, $m]; }
    public function SetTimerInterval($n, $ms) {}
    public function SetValue($i, $v) {}
}
function IPS_GetObjectIDByIdent($ident, $id) { return false; }

require __DIR__ . '/../TibberGridReward/module.php';

class TgrResolutionTest extends TibberGridReward {
    protected function HttpPost(string $url, string $body, bool $auth, ?string $token = null): ?array {
        global $S;
        $key = str_contains($body, 'QUARTER_HOURLY') ? 'quarter' : 'hourly';
        $S['queries'][] = $key;
        $info = $S[$key];
        return $info === null ? null : ['data' => ['viewer' => ['home' => ['currentSubscription' => ['priceInfo' => $info]]]]];
    }
    public function fetch() { $r = new ReflectionMethod(TibberGridReward::class, 'FetchAndCachePriceCurve'); return $r->invoke($this); }
}
$m = (new ReflectionClass('TgrResolutionTest'))->newInstanceWithoutConstructor();

$fails = 0;
function expect(string $label, bool $ok, string $detail = ''): void {
    global $fails;
    echo ($ok ? 'OK    ' : 'FEHLER') . " $label" . (($detail !== '' && !$ok) ? "\n        -> $detail" : '') . "\n";
    if (!$ok) { $fails++; }
}
/** Rohantwort eines Tages in der Form von Tibber; $dayOffset 0 = heute. */
function raw(int $dayOffset, int $step, float $price): array {
    $start = strtotime(date('Y-m-d', time()) . ' 00:00:00') + $dayOffset * 86400;
    $out = [];
    for ($t = $start; $t < $start + 86400; $t += $step) {
        $out[] = ['startsAt' => date('c', $t), 'total' => $price, 'energy' => $price / 2, 'tax' => $price / 2, 'level' => 'NORMAL'];
    }
    return $out;
}
/** Slot-Breiten je Tag der gespeicherten Kurve. */
function widths(): array {
    global $S;
    $o = [];
    foreach (json_decode($S['attrs']['PriceCache'] ?? '{}', true)['slots'] ?? [] as $s) {
        $d = (int) round((strtotime(date('Y-m-d', $s['start'])) - strtotime(date('Y-m-d'))) / 86400);
        $o[$d][$s['end'] - $s['start']] = ($o[$d][$s['end'] - $s['start']] ?? 0) + 1;
    }
    return $o;
}
function fresh(string $pref = 'auto'): void {
    global $S;
    $S['props'] = ['PriceResolution' => $pref, 'PriceHomeID' => 'h1'];
    $S['attrs'] = ['PriceApiTokenSecret' => 'tok'];
    $S['log'] = []; $S['queries'] = []; $S['quarter'] = null; $S['hourly'] = null;
}
function warnings(): int { global $S; return count(array_filter($S['log'], fn($l) => $l[0] === KL_WARNING)); }
function setAge(): void { global $S; $c = json_decode($S['attrs']['PriceCache'], true); $c['fetchedAt'] -= 1200; $S['attrs']['PriceCache'] = json_encode($c); }
function fetchedAt(): int { global $S; return (int) json_decode($S['attrs']['PriceCache'], true)['fetchedAt']; }

// 1) Normalfall: Viertelstunden
fresh();
$S['quarter'] = ['today' => raw(0, 900, 0.3), 'tomorrow' => raw(1, 900, 0.31)];
$m->fetch();
expect('Normalfall: heute und morgen viertelstündlich', (widths()[0][900] ?? 0) === 96 && (widths()[1][900] ?? 0) === 96, json_encode(widths()));

// 2) Aussetzer: Viertelstunden-Abfrage scheitert, Stunden kämen -> vorhandene Kurve bleibt
setAge();
$before = fetchedAt();
$S['quarter'] = null;
$S['hourly'] = ['today' => raw(0, 3600, 0.3), 'tomorrow' => raw(1, 3600, 0.31)];
$m->fetch();
expect('Aussetzer: Viertelstunden bleiben erhalten (kein Rückfall auf Stunden)', (widths()[0][900] ?? 0) === 96 && !isset(widths()[0][3600]) && (widths()[1][900] ?? 0) === 96, json_encode(widths()));
expect('Aussetzer ohne neue Daten: Abrufzeitpunkt bleibt der alte (nicht als frisch ausgegeben)', fetchedAt() === $before);
expect('Aussetzer: genau eine Warnung', warnings() === 1);
$m->fetch();
expect('zweiter Aussetzer: keine weitere Warnung', warnings() === 1);

// 3) Wieder verfügbar
$S['quarter'] = ['today' => raw(0, 900, 0.4), 'tomorrow' => raw(1, 900, 0.41)];
$m->fetch();
$msg = array_values(array_filter($S['log'], fn($l) => $l[0] === KL_MESSAGE));
expect('Viertelstunden wieder da: übernommen, einmal gemeldet', fetchedAt() > $before && count($msg) === 1 && ($S['attrs']['PriceFallbackActive'] ?? true) === false, json_encode($S['log']));

// 4) Morgen fehlt noch: Stunden füllen nur den neuen Tag
fresh();
$S['quarter'] = ['today' => raw(0, 900, 0.3), 'tomorrow' => []];
$m->fetch();
setAge(); $before = fetchedAt();
$S['quarter'] = null;
$S['hourly'] = ['today' => raw(0, 3600, 0.3), 'tomorrow' => raw(1, 3600, 0.35)];
$m->fetch();
expect('Aussetzer mit neuem Morgen: heute bleibt viertelstündlich, morgen stündlich ergänzt', (widths()[0][900] ?? 0) === 96 && (widths()[1][3600] ?? 0) === 24, json_encode(widths()));
expect('… dann ist der Abrufzeitpunkt neu', fetchedAt() > $before);

// 5) Tageswechsel wie am 08.12.: gestriger "Morgen" liegt als heutiger Tag im Cache
fresh();
$S['attrs']['PriceCache'] = json_encode(['fetchedAt' => time() - 1200, 'slots' => array_map(
    fn($r) => ['start' => strtotime($r['startsAt']), 'end' => strtotime($r['startsAt']) + 900, 'price' => 30.0],
    array_merge(raw(-1, 900, 0.3), raw(0, 900, 0.31)))]);
$S['quarter'] = null;
$S['hourly'] = ['today' => raw(0, 3600, 0.31), 'tomorrow' => []];
$m->fetch();
expect('Tageswechsel: heutige Viertelstunden bleiben (der Fall vom 08.12.)', (widths()[0][900] ?? 0) === 96 && !isset(widths()[0][3600]), json_encode(widths()));

// 6) Reiner Stundentarif: wie bisher, ohne Warnung
fresh();
$S['hourly'] = ['today' => raw(0, 3600, 0.3), 'tomorrow' => []];
$m->fetch();
setAge(); $before = fetchedAt();
$m->fetch();
expect('Stundentarif: Stundenwerte, Abrufzeitpunkt aktualisiert sich, keine Warnung', (widths()[0][3600] ?? 0) === 24 && fetchedAt() > $before && warnings() === 0, json_encode(widths()));

// 7) Beide Abfragen scheitern: Cache bleibt
$S['hourly'] = null;
$before = $S['attrs']['PriceCache'];
expect('beide Abfragen scheitern: Rückgabe false, Cache unverändert', $m->fetch() === false && $S['attrs']['PriceCache'] === $before);

// 8) Erzwungene Auflösungen unverändert
fresh('quarter'); $S['hourly'] = ['today' => raw(0, 3600, 0.3), 'tomorrow' => []];
expect('"viertelstündlich erzwingen": fragt nie stündlich ab', $m->fetch() === false && $S['queries'] === ['quarter']);
fresh('hourly'); $S['hourly'] = ['today' => raw(0, 3600, 0.3), 'tomorrow' => []];
$m->fetch();
expect('"stündlich erzwingen": nur Stundenabfrage, keine Warnung', $S['queries'] === ['hourly'] && (widths()[0][3600] ?? 0) === 24 && warnings() === 0);

echo "\n" . ($fails === 0 ? 'ALLE PRÜFUNGEN BESTANDEN' : "$fails FEHLER") . "\n";
exit($fails === 0 ? 0 : 1);
