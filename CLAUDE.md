# Hinweise für die Arbeit an diesem Repository

## Der Modul-Verbund

Dieses Repo gehört zu einer Gruppe eigenständiger IP-Symcon-Module, die zusammenwirken. An
ihnen wird teilweise **gleichzeitig in getrennten Sitzungen** gearbeitet, die sich auf
gemeinsame Regeln und dokumentierte Schnittstellen geeinigt haben.

| Modul | Rolle | Repo / lokale Kopie | Vertrag zu uns |
|---|---|---|---|
| **Tibber Grid Rewards** (dieses Repo) | Erlös-/Vermarktungssignale | `DG65/NRGTibberGridRewards` | — |
| **InverterHub** | Wechselrichter messen, darstellen, steuern | `DG65/InverterHub` · `../InverterHub` | keiner; konsumiert unsere Statusvariablen |
| **MeterHub** | Energiezähler (Modbus TCP) | `DG65/MeterHub` · `../MeterHub` | keiner |
| **Prognose** (EnergiePrognose) | PV- und Verbrauchsprognose | `DG65/Prognose` · `../Prognose` | keiner |
| **HeishaMon** | Panasonic-Wärmepumpe | `DG65/HeishaMon` | keiner |
| **StromGedacht** | Netzampel (TransnetBW) | `DG65/StromGedachtWidget` | Vorbild für unsere `DataActions`-Regel-Engine + Kachel-Editor |
| **Tessie** | Tesla-Fahrzeuge (Wallbox-SOC) | `DG65/Tessie` | keiner |
| **EMS** | Entscheidungslogik / Batteriefahrweise | EMS-Repo · `../EMS` | konsumiert unsere Statusvariablen (`Delivering`, `GridRewardMode`, `GridRewardWallboxRequest`) und `TIBBERGR_GetPriceCurve()` (Preiskurve, optional) |
| **ChargerHub** | Wallboxen (Modbus TCP) | `DG65/ChargerHub` | keiner (Stand: Gerüst v0.1.0, noch ohne Fachlogik) |
| **MigrationsHub** | Migration von Bestandsgeräten/Archivwerten | `DG65/MigrationsHub` | keiner (Stand: Gerüst v0.1.0, noch ohne Fachlogik) |
| **Börsenpreis** | Day-Ahead-Börsenpreise ohne Tibber-Konto | `DG65/NRGBoersenpreis` | konsumiert seit 14.09.2026 optional `TIBBERGR_GetPriceCurve()` (nur `basis='endkunde'`, Major 1) für die Energie-Manager-Preisvariable — VOR EMS/Dashboard eine Änderung an `GetPriceCurve()` ankündigen, nicht nur an die beiden bisherigen Konsumenten denken |

### Grundregel: jedes Modul bleibt eigenständig — und das wird geprüft

Kein Modul darf ein anderes voraussetzen. Kopplungen liegen hinter `function_exists(...)`
bzw. `IPS_ModuleExists(...)`; fehlt der Partner, entfallen nur Zusatzfunktionen — es darf
nichts brechen.

**Das ist kein Stilthema.** Der Aufruf einer nicht vorhandenen Funktion ist in PHP ein
**Fatal Error**. Das oft vorangestellte `@` unterdrückt ihn **nicht** — es unterdrückt nur
Warnungen. Fehlt der Wächter und ist das Partnermodul nicht installiert, bricht die Instanz
hart ab, statt die Zusatzfunktion wegzulassen.

Damit die Zusage jederzeit belegbar ist statt nur behauptet:

```
php .tools/check-standalone.php
```

(Ordner bewusst `.tools` mit führendem Punkt: Die Symcon-Store-Prüfung scannt jeden
Top-Level-Ordner als Modul-Kandidaten und meldet einen Fehler, wenn dort kein `module.json`
liegt — ein sichtbarer `tools/`-Ordner hat genau das ausgelöst. Versteckte Ordner werden vom
Scanner übersprungen.)

Der Prüfer durchsucht alle PHP-Dateien nach Aufrufen fremder Modulpräfixe (`MHUB_`, `PVF_`,
`HEISHA_`, `SGW_`, `TESSIE_`, `EMS_`, `GWET_`) und meldet jeden, der **in seiner aufrufenden
Funktion** keinen passenden `function_exists()`-Wächter hat. Kommentare und Zeichenketten
werden vorher entfernt, damit dokumentierte Beispielaufrufe keinen Fehlalarm auslösen.
Rückgabewert 0 = sauber, 1 = mindestens eine ungesicherte Stelle (für CI geeignet). Aktuell
(Stand 2.0.0) ruft dieses Modul keine fremden Modulfunktionen auf — die Prüfung läuft trotzdem
mit, damit das bei künftigen Kopplungen (z. B. `SGW_GetState()`) sofort auffällt, falls der
Wächter vergessen wird. Kommt ein Partnermodul dazu, dessen Präfix in `FOREIGN_PREFIXES`
ergänzen.

### Grundregel: `ReadPropertyXXX()`/`ReadAttributeXXX()` nie ungecastet verwenden

**Immer `ReadPropertyStringSafe()`/`-IntegerSafe()`/`-FloatSafe()`/`-BooleanSafe()` (bzw. die
`Attribute`-Pendants) nutzen, nie die rohen SDK-Methoden direkt** — die liefern `false` statt
des erwarteten Typs, wenn sie aufgerufen werden, während die Instanz gerade neu geladen wird
(Kernel-Runlevel noch nicht `KR_READY`, oder die Instanz existiert zwischen zwei
Modul-Updates kurz nicht). Reale Live-Abstürze, kein theoretisches Risiko: `GetPasswordSecret()`/
`GetPriceApiToken()` (2.8.6, OCPPHub-Fund), `GetDataActions()` und `ColorHex()` in der Kachel
(2.8.10, Dashboard-Fund) — dieselbe Fehlerklasse dreimal unabhängig live aufgetreten. Die
Safe-Wrapper sind einfache `(TYPE)`-Casts (isoliert getestet, `false` wird sauber zu `0`/`0.0`/
`false`/`''`), direkt nach `Destroy()` in beiden Modulklassen definiert. Zusätzlich ignoriert
`MessageSink()` in beiden Modulen Nachrichten, solange `IPS_GetKernelRunlevel() !== KR_READY`
oder die eigene Instanz gerade nicht existiert, mit try/catch um die eigentliche Verarbeitung.

### Steuerhoheit: nur das EMS regelt die Batterie

Wichtigste Absprache im Verbund, weil sie sonst schwer auffindbare Fehler erzeugt:

1. **Das EMS ist die einzige Steuerhoheit auf der Batterie.** Es entscheidet.
2. **InverterHub ist reine Ausführungsschicht** — es setzt um, es entscheidet nicht.
3. **Signalmodule (wir eingeschlossen) steuern nicht direkt durch.**

Hintergrund: Dieses Modul hat eine generische „Wenn→Dann"-Regel-Engine (`DataActions`), mit
der sich **ohne eine Zeile Code** Regeln auf beliebige Zielvariablen legen ließen — auch auf
InverterHub- oder GoodweET-Variablen. Dann plant das EMS ein ECO-Fenster, während parallel
eine Tibber-Regel eine Ladevorgabe schreibt — zwei Regler auf derselben Batterie, beide
„korrekt". Deshalb: Regeln in diesem Modul zeigen auf Anzeige-/Automatisierungsziele, **nicht**
auf die Batteriesteuerung selbst; die Statusvariablen (`Delivering`, `GridRewardMode`,
`GridRewardWallboxRequest`) sind der vorgesehene Weg, über den das EMS die Signale konsumiert.

**Präzisierung (EMS, 24.07.2026) — zwei grundverschiedene Situationen:**
- **Situation A** (das EMS selbst besitzt den Schreibkanal — eigene Optimierung, §14a, Komfort,
  Direktvermarktung): echte interne Prioritätsordnung, das EMS kann aktiv steuern/übersteuern.
- **Situation B** (unser Fall): Ein externer Akteur besitzt den Schreibkanal **komplett außerhalb**
  des EMS — Tibber steuert direkt über die go-e-Cloud bzw. die Tesla-API, nicht über eine
  IPS-Variable, die das EMS sehen oder überschreiben könnte. **Das EMS hat hier keine
  Override-Möglichkeit und ohne unser Modul nicht einmal eine Benachrichtigung.**

Daraus folgt die genaue Rolle von `GetActiveControls` (seit 2.7.0 umgesetzt, EMS-Format final):
**nicht** um selbst zu steuern oder dem EMS ein Eingreifen zu ermöglichen, sondern damit das EMS
**nachträglich erkennt**, dass Tibber gerade steuert (`managedBy`-artiges Feld, siehe InverterHubs
`controlAuthority`), und **andere** Ressourcen umleitet — kein Override, nur Reaktion. „Tibber und
go-e wissen nichts von der Steuerung dahinter" ist dabei ausdrücklich bestätigt, nicht nur unsere
eigene Vermutung.

**Verbund-Prinzip (ebenfalls 24.07.2026):** Kein Abfangen/Nachahmen von Hersteller-Protokollen
(MITM/Impersonation gegenüber Tibber/go-e/Tesla), auch nicht zur besseren Erkennung — ausdrücklich
erwogen und verworfen, weil es sich nicht auf andere NRG-Stack-Nutzer verallgemeinern ließe.

**Präzisierung dazu (24.07.2026, wegen `SetVehicleSetting`, siehe unten):** Das Prinzip verbietet,
FREMDE Protokolle/Geräte ohne Berechtigung abzufangen oder nachzuahmen, um unautorisiert Kontrolle
zu erlangen. Es verbietet NICHT, dass Dietmar den Netzwerkverkehr seiner EIGENEN App auf seinem
eigenen Gerät mit seinem eigenen Konto mitschneidet, um eine von Tibber selbst dort verwendete,
aber nicht dokumentierte API-Mutation zu identifizieren — das ist Introspektion des eigenen
Datenverkehrs, keine Impersonation eines fremden Systems. `SetVehicleSetting()` nutzt genau das:
eine per Mitschnitt gefundene, aber mit dem regulären Login authentifizierte Mutation, keinen
Fremdprotokoll-Bypass. Die Grid-Rewards-Subscription und die Preiskurve laufen weiterhin über die
offiziellen bzw. bereits dokumentierten Wege.

### Zusammenarbeit der Sitzungen

Die Sitzungen **teilen kein Gedächtnis**. Was einer gesagt wird, wissen die anderen nicht — der
Abgleich funktioniert ausschließlich über ausdrückliche Nachrichten. Es gibt **keine Hierarchie**
zwischen ihnen; die Zuständigkeiten oben sind Absprache, nicht Rangordnung. Auftraggeber ist
der Repo-Eigentümer.

Bei Anliegen, die mehrere Module betreffen, wird die zuständige Sitzung angesprochen und
gebeten, es weiterzureichen — nicht im fremden Repo selbst gearbeitet.

**Koordinationsmodell (Stand 2026-07-21, von der EMS-Sitzung mitgeteilt):** Dietmar ist der
zentrale Ansprechpartner für den gesamten Verbund; die übergreifende Koordination läuft über ihn.
Modul-Sitzungen werden von ihm nur bei modulspezifischen Aufgaben direkt angesprochen.

### Sprachregel: alles Nutzersichtbare auf Deutsch (Anweisung Dietmar, 2026-07-22)

Keine Anglizismen und keine englischen Ausdrücke/Sätze in dem, was der Nutzer zu sehen bekommt:
Formularbeschriftungen, Hinweis- und Warntexte, Fehler- und Statusmeldungen, Rückgabe-Texte,
Log-/Debug-Meldungen, Variablen- und Profilnamen, README. Ersetzungen z. B. Dry-Run → Probelauf,
Link → Verknüpfung, Event → Ereignis, Button → Schaltfläche, Scan → Suche.

**Ausgenommen (Umbenennen bräche Verträge):** Bezeichner im Code (Klassen, Methoden, Properties und
vor allem **Idents** — Idents sind API und werden nie umbenannt), feststehende IP-Symcon-/
Technikbegriffe sowie Feldnamen der Gegenstelle. Hier konkret unangetastet:

- die Vertragsfelder von `TIBBERGR_GetPriceCurve` (`start`/`end`/`price`/`basis`/`netzentgelt`/
  `level`/`level_tibber`) und ein künftiges `GetActiveControls` — Feldnamen englisch,
  Anzeigetexte deutsch;
- die Rohwerte der Tibber-API (`Delivering`, `excess`/`shortage`), insbesondere der **Inhalt der
  Variable `StateReason`**: Der ist ausdrücklich als Rohwert dokumentiert, `DetermineMode()` wertet
  ihn aus, und Nutzerregeln vergleichen darauf — eine Eindeutschung wäre ein stiller Bruch.

**Wo solche Zustände angezeigt werden, wird deutsch beschriftet.** Umgesetzt: `State` (über
`Translate()`), das Modus-Band der Kachel, und `CurrentPriceLevel` (`TranslatePriceLevel()`, 1:1 —
fünf Tibber-Stufen bleiben fünf, das Zusammenfassen/Bewerten bleibt Sache des EMS).

Zwei Praxishinweise (aus der Umstellung von InverterHub, gelten auch hier):

1. **Nach dem Ersetzen den Diff durchsehen, kein blindes `replace_all`.** Ändert sich das Genus,
   bricht der Satz: aus „keinen abhängigen Dropdown" wird „**keine abhängige** Auswahlliste", aus
   „eine Checkbox, **die** …" wird „ein Häkchen, **das** …".
2. **Fachbegriffe und Produktnamen nicht überdehnen.** Stehen bleiben: „Grid Rewards" (Produktname),
   WebSocket, API, Webfront, Tile, Modbus. Ersetzt wurden Button → Schaltfläche, Dropdown →
   Auswahlliste, Checkbox → Häkchen, Push → Meldung, Slot → Zeitabschnitt.
   **Sonderfall Token:** Im Verbund gilt Token → Zugangsschlüssel. Bei uns heißt das Ding auf
   Tibbers Website aber wörtlich „Personal Access Token" — wer dort etwas anderes sucht, findet es
   nicht. Deshalb steht im Formular „Zugangsschlüssel (bei Tibber ‚Personal Access Token')": deutsch
   zuerst, Originalbezeichnung als Suchhilfe dahinter. Diese Kombination bitte beibehalten.
3. Formularelementtypen (`"type": "Button"`) sind Code, keine Anzeigetexte — unangetastet lassen.

### Emojis: erwünscht, wo sie Nutzen stiften (Entscheidung Dietmar, 2026-07-23)

Kanonischer Wortlaut (Steward: MigrationsHub) — ersetzt jede frühere „keine Emojis"-Regel:

- **Erwünscht, wo sie Nutzen stiften:** (1) als **Panel-Icon** — ein Zeichen am Anfang einer
  ExpansionPanel-Überschrift (📖🔌📊), Ersatz fürs fehlende `icon`-Feld; (2) als
  **Status-/Aufmerksamkeitssymbol** (✅❌⚠️💡ℹ️) dort, wo etwas beim Lesen Aufmerksamkeit erfordert
  oder herausgestellt werden soll (Status, Warnungen, wichtige Hinweise) — sie bringen Fokus und
  Auflockerung.
- **Faktenlage:** Kein Symcon-Store-Review hat Emojis je beanstandet; die frühere „keine Emojis"-Regel
  war präventiv und ist aufgehoben.
- **Beobachtungsklausel:** Sollte je ein Stable-Review Emojis bemängeln, entscheidet der Verbund neu
  (Rückfall: gemeinsam emoji-frei).

Konsequenz hier: Unsere bestehenden Emoji-Captions (📖 Doku, 🎨 Statusfarben, 🧾 Tarif & Netzentgelt,
⚠️/ACHTUNG-Hinweise …) bleiben und sind ausdrücklich erwünscht — kein Ausbau.

## Öffentlicher Vertrag: Preiskurve (`TIBBERGR_GetPriceCurve`, seit 2.1.0)

Zweite, von Grid Rewards komplett unabhängige Anbindung: die **offizielle** Tibber-API (Personal
Access Token, `https://api.tibber.com/v1-beta/gql`), NICHT die App-API. Grund für den eigenen Token
statt Weiterreichen aus TibberV2: bewusste Entkopplung von einem Fremdmodul, dessen Pflegezustand
wir nicht beeinflussen können (InverterHub hat dort eine 146 Tage alte Preisdatum-Variable gefunden —
Beleg genug).

```php
TIBBERGR_GetPriceCurve(int $id): array
// Liste, aufsteigend nach 'start'. Lücken sind zulässig - keine lückenlose Abdeckung annehmen.
// [[ 'start'=>int (inklusiv), 'end'=>int (EXKLUSIV, Intervall [start,end)),
//    'price'=>float (ct/kWh brutto, NICHT EUR/kWh),
//    'basis'=>'endkunde', 'netzentgelt'=>'enthalten',
//    'level'=>null, 'level_tibber'=>string|null,
//    // nur wenn Formular "Tarif & Netzentgelt" aktiv (seit 2.4.0):
//    'components'=>['spot','beschaffung','netzentgelt','steuernAbgaben'] (ct/kWh NETTO),
//    'vat'=>float (%), 'tibberEnergy'=>float|null, 'tibberTax'=>float|null ], …]
```

- **`basis`/`netzentgelt` sind konstant**, weil dieses Modul ausschließlich den vollständigen
  Tibber-Endkundenpreis liefert (inkl. evtl. zeitvariabler Netzentgelte wie §14a Modul 3) — nie einen
  reinen Spotpreis. Für Nicht-Tibber-Kunden ist das explizit NICHT unsere Baustelle; das wäre ein
  eigenes, netzbetreiberspezifisches Overlay-Modul (Werte dürfen nirgends fest im Code stehen, ~850
  Netzbetreiber in Deutschland).
- **`level` ist bewusst IMMER `null`** (Korrektur nach MeterHub-Review, 2.1.1): `CHEAP`/`NORMAL`/
  `EXPENSIVE` wäre Tibbers eigenes, aus einem gleitenden Mittel berechnetes Vokabular — eine
  Spotpreis-Quelle hat das nicht und müsste es nachbilden. Zwei verschiedene Berechnungen im selben
  Feld hätten bei identischer Preislage je nach Quelle zu unterschiedlichen EMS-Entscheidungen führen
  können, ohne dass es auffällt. Die Einstufung ist deshalb Sache des EMS, einheitlich für alle
  Quellen (Steuerhoheits-Regel: Entscheidungen gehören dorthin, nicht in die Signalquelle). Tibbers
  **unveränderter** Rohwert (5-stufig, `VERY_CHEAP…VERY_EXPENSIVE`) bleibt separat in
  `level_tibber` erhalten — dort NICHT auf 3 Stufen abbilden oder sonst verändern, sonst entsteht
  wieder eine zweite Taxonomie.
- **`end` ist exklusiv**, berechnet aus dem Abstand zum nächsten Slot (Tibber liefert je nach Tarif
  Stunden- oder Viertelstunden-Werte, kein explizites Dauer-Feld): bei aneinandergrenzenden Slots ist
  `end` des einen exakt gleich `start` des nächsten. Der letzte Slot übernimmt die Dauer des
  vorherigen (Fallback 3600 s bei nur einem Slot). Abfrage beim Konsumenten also
  `now >= start && now < end`.
- **`components` (seit 2.4.0, Rechnungsprüfung, EMS-abgestimmt):** Zerlegung des Endkundenpreises in
  {spot, beschaffung, netzentgelt, steuernAbgaben} (ct/kWh NETTO), plus `vat` (%) und Tibbers rohe
  Zweiteilung `tibberEnergy`/`tibberTax` als **unabhängige Kreuzprobe-Anker**. Nur vorhanden, wenn im
  Formular „Tarif & Netzentgelt" aktiviert. Wie bei `level`: `components` ist eine **Rekonstruktion**
  aus der Config, `price` bleibt Tibbers maßgebliche Zahl — Abweichung = Prüfbefund, kein Bug. `spot`
  wird als Rest gebildet (Summe der components = price_netto per Konstruktion) und **kann negativ
  sein** (echte negative Börsenpreise) — nicht „reparieren". Netzgebiets-Werte stehen im Formular,
  bundesweite Sätze (Stromsteuer/Offshore/KWK/§19/MwSt) als Konstanten `TAX_*` im Modul (jährlich
  pflegen, `TAX_STAND`). **Seit 14.09.2026 auch bei Börsenpreis als eigene
  Konstanten dupliziert, gleicher Stand 06/2026** — bei einer Änderung (z. B. Jahreswechsel) dort
  Bescheid geben, sonst laufen die beiden Module auseinander. FIXE Positionen (Netz-Grundpreis, §14a-Reduzierung, Tibber-Grundgebühr)
  gehören NICHT in `components` (nicht per kWh) — sie kommen über `TIBBERGR_GetTariffConfig()` (zweiter
  Vertrag, seit 2.4.0): fixe Positionen für die Monats-Endabrechnung, jeweils Jahresbetrag + /365-
  Tageswert, plus `campaigns` (befristete Rabatte, `amountMonth` signiert, `validFrom`/`validUntil` als
  Unix-Zeitstempel wie start/end, 0 = offen). Die Monats-Endabrechnung baut das **EMS** (multipliziert
  `components` × geeichte Slot-Energie aus dem Zähler, addiert die fixen Positionen, wendet die §14a-
  „nicht < 0"-Kappung an — die hängt vom Tages-Netzentgelt ab, das wir nicht kennen). Live gegen
  Dietmars Anlage verifiziert: `spot` deckt sich mit `tibberEnergy` auf ~0,01 ct/kWh über alle
  Tarifstufen; Modell trifft die Juni-Rechnung (90,58 € netto) exakt.
- Läuft unabhängig vom Grid-Rewards-Status: eigene Properties (`PriceApiToken`, `PriceHomeID`), eigene
  Attribute (`PriceHomes`, `PriceCache`), eigener Timer (`PriceRefresh`, alle 20 Minuten — häufig genug,
  um die Preise für den Folgetag zeitnah zu übernehmen, sobald Tibber sie veröffentlicht, üblicherweise
  zwischen 13 und 14 Uhr). Ein fehlender/ungültiger Token darf den Grid-Rewards-Teil nicht
  beeinträchtigen und umgekehrt — siehe `ApplyPriceChanges()`, getrennt von den Active/Email/Password-
  Prüfungen in `ApplyChanges()`.
- Signaturänderungen an `GetPriceCurve()` ankündigen (aktuell konsumiert von EMS); interne Umbauten
  (z. B. Cache-Format) sind frei, solange die Rückgabestruktur stabil bleibt.

## Öffentlicher Vertrag: Aktive Fremdsteuerung (`TIBBERGR_GetActiveControls`, seit 2.7.0)

Erkennungsmechanismus für Situation B (siehe Steuerhoheit oben) — **kein Override**. Rückgabe je
Flex-Gerät, das GERADE (Momentanzustand, nicht Verlauf) `GridRewardDelivering` ist; leeres Array,
wenn keins gerade aktiv ist:

```php
TIBBERGR_GetActiveControls(int $id): array
// [[ 'contractVersion'=>'2.0', 'type'=>'vehicle'|'battery'|'charger' (charger bislang nie - Tibbers
//    Schema kennt aktuell nur Vehicle/Battery, offen falls Tibber erweitert),
//    'deviceId'=>string (seit 2.0, siehe unten), 'name'=>string, 'make'=>string (Tibbers Rohwert),
//    'managedBy'=>'tibber' (fix), 'reason'=>string (Klartext inkl. Uhrzeit),
//    'since'=>int (Unix, Beginn der durchgehenden Delivering-Flanke), 'valid'=>bool ], …]
```

- **`type`-Enum musste nachgebessert werden**: Das zuerst freigegebene Format kannte nur
  `'charger'|'vehicle'`. Live gegen Dietmars `FlexDevices` geprüft und an EMS zurückgemeldet: Tibbers
  echtes Schema hat `GridRewardVehicle`/`GridRewardBattery`, kein `GridRewardCharger`. EMS hat
  daraufhin `'battery'` ergänzt — genau der Fall, der beim GoodWe-Speicher-Rollout real wird.
- **`since` wird selbst nachgehalten** (Attribut `FlexDeviceSince`, Schlüssel `"vehicle:<id>"`/
  `"battery:<id>"`): Tibbers API liefert nur den Momentanzustand, kein „seit wann". Gepflegt in
  `UpdateFlexDeviceSince()`, aufgerufen aus `ProcessGridReward()` bei jedem Status (auch bei
  `Simulate()`). Neue Flanke → Zeitstempel jetzt; endet die Flanke, wird der Eintrag entfernt, damit
  eine spätere erneute Flanke wieder bei „jetzt" beginnt statt einen alten Wert fortzuschreiben.
- **`deviceId` seit contractVersion 2.0 = Tibbers echte `vehicleId`/`batteryId` (String-UUID)**,
  Bruch ggü. 1.0 (dort fälschlich immer `0` als int) — OCPPHub-Anfrage 27.08.2026 deckte auf, dass
  wir dieses Feld schon abfragen (siehe GraphQL-Query in `SubscribeData()`), aber bis dahin
  ungenutzt verworfen hatten. **WICHTIG, unbedingt an Konsumenten kommunizieren:** Das ist Tibbers
  INTERNE ID, KEINE VIN und KEINE lokale Symcon-Instanz-ID — ohne eine manuell gepflegte
  Kreuzreferenz lässt sie sich nicht automatisch einer lokalen Tessie-/GoodweET-Instanz zuordnen
  (Tessie hat laut eigener Absprache bewusst **keinen** Vertrag dafür, `DG65/Tessie`, „rein
  konfigurativ"). Nutzen: stabil über mehrere Aufrufe hinweg, unterscheidet mehrere Fahrzeuge/
  Speicher zuverlässig voneinander — aber kein Ersatz für eine echte Cross-Reference. `name`/`make`
  bleiben der Weg zur menschenlesbaren Identifikation, als Näherung (nicht sichere Aussage) geeignet,
  solange Fahrzeugnamen zwischen den Systemen nicht garantiert übereinstimmen.
- **`valid`** = `InstanceStatus === 102` (WS-Verbindung aktiv). Kein separates Politur-Timing, da
  Grid-Reward-Status ohnehin per Live-Push kommt, nicht gepollt.

## Öffentlicher Vertrag: Fahrzeug-Einstellung setzen (`TIBBERGR_SetVehicleSetting`, seit 2.8.0)

**Erste Schreibfunktion des Moduls gegen Tibber** (alles vorherige war reines Lesen). Setzt EINE
Smart-Charging-Präferenz eines Fahrzeugs über die reverse-engineerte Mutation `setVehicleSettings`
(per Netzwerk-Mitschnitt von Dietmar ermittelt, NICHT Teil von Tibbers offizieller/dokumentierter
API — kann sich jederzeit ändern). Vor dem Bauen ausdrücklich bei Dietmar direkt in der Sitzung
rückbestätigt (nicht nur die EMS-Weiterleitung übernommen), weil es eine neue Aktionskategorie ist.

```php
TIBBERGR_SetVehicleSetting(int $id, string $VehicleId, string $Key, ?string $Value): array
// ['contractVersion'=>'1.0', 'success'=>bool, 'error'=>string|null,
//  'charging'=>array|null (targetedStateOfCharge/targetedDepartureTime/departureTimes aus der
//  Mutation-Antwort, zur Bestätigung)]
```

- **Live verifiziert (24.07.2026):** Dietmar hat den Aufruf direkt über die IPS-Konsole
  (Instanzfunktionen → „Führe erweiterte Instanzfunktion aus") mit `departureTimes.monday` =
  `"07:00:00"` auf Fahrzeug „Kohlekasten" ausgelöst — funktioniert einwandfrei. Wichtiger Fund dabei:
  Aufrufe über die Automatisierungs-Werkzeuge (Claude-eigenes `php_eval`/Skript-Ausführung) brechen
  bei JEDEM ausgehenden Netzwerkaufruf (auch reinem `curl` zu einer beliebigen Adresse, unabhängig von
  Tibber) still ab — kein PHP-Fehler, keine Exception, nur ein sofortiges „Erfolgreich" ohne echte
  Ausgabe. Live-Tests von Funktionen mit echtem HTTP-Zugriff müssen daher über die IPS-Konsole selbst
  laufen, nicht über die Automatisierungswerkzeuge. In der Tibber-App selbst aktualisiert sich die
  Abfahrtszeit-Anzeige übrigens nicht sofort, sondern erst nach einem Ansichtswechsel — reines
  App-UI-Verhalten, kein Hinweis auf ein Problem bei uns.
- **Kein Zwei-Regler-Problem** (mit EMS abgestimmt): setzt eine Präferenz INNERHALB von Tibbers
  eigenem Smart-Charging-Algorithmus (Abfahrtszeit, Mindest-SoC, an/aus, Solar-Berücksichtigung),
  keinen konkurrierenden Schreibkanal wie bei go-e/InverterHub. Tibber optimiert weiterhin selbst;
  wir geben nur mehr Information rein, kein „Lade jetzt!".
- **`$Key` auf eine Allowlist beschränkt** (`ALLOWED_VEHICLE_SETTING_KEYS`): `online.vehicle.
  smartCharging.{isEnabled, minChargeLimit, isChargingOnOverProductionEnabled, departureTimes.
  <wochentag>}`. Kein generischer Freitext-Schreibzugriff auf beliebige Tibber-Einstellungen — neue
  Schlüssel erst nach erneuter Verifikation per Mitschnitt ergänzen, nicht raten.
- **`$Value` ist nullable, als String übergeben** (einheitliche Aufrufschnittstelle), wird aber je
  nach `$Key`-Art als NATIVER GraphQL-Typ gesendet — per Netzwerk-Mitschnitt vollständig verifiziert
  (EMS-Sitzung, 24.07.2026, drei separate Mitschnitte für alle vier Grundtypen): `isEnabled`/
  `isChargingOnOverProductionEnabled` → Bool-Literal `true`/`false` OHNE Anführungszeichen,
  `minChargeLimit` → Int-Literal OHNE Anführungszeichen, `departureTimes.*` → String-Literal
  `"HH:MM:SS"` oder `$Value === null` → echtes GraphQL-`null` (bestätigter Sentinel zum Löschen einer
  Abfahrtszeit, **kein** leerer String). Tibber nimmt kein einheitliches String-Encoding entgegen —
  ein Bool/Int als JSON-String gesendet, würde vom falschen Typ abgelehnt oder falsch interpretiert.
- **Werte als Literale, nicht als GraphQL-Variablen** eingebettet (`json_encode()` fürs
  String-Escaping, Bool/Int als reine Zahlen-/Wort-Literale ohne Quoting): Der Typname des
  Settings-Eingabeobjekts ist wegen deaktivierter Introspektion (siehe unten) nicht bekannt, Literale
  kommen ohne Typdeklaration aus. Injektionssicherheit isoliert getestet (Wert mit
  Anführungszeichen/Backslash/Zeilenumbruch bricht die Query nicht auf). **Beim ersten isolierten Test
  einen zweiten eigenen Bug gefunden**, nachdem EMS die native Typzuordnung nachgeliefert hatte: die
  erste Fassung hatte Bool/Int ebenfalls per `json_encode()` als String (`"true"`, `"30"`) gesendet,
  statt sie unquoted als GraphQL-Bool/Int-Literal einzusetzen — vor jedem Live-Aufruf korrigiert und
  gegen alle vier Typen erneut isoliert getestet.
- **Grobe Wertprüfung je Schlüsselart** vor dem Senden (Bool als „true"/"false", minChargeLimit als
  Vielfaches von 5 in [0,75], departureTimes als „HH:MM:SS"/leer/null) — Tibbers Backend bleibt die
  maßgebliche Validierung, das hier fängt nur Tippfehler ab. **Beim ersten isolierten Test zwei
  eigene Bugs gefunden**: `substr($Key, -14) === '.minChargeLimit'` und
  `substr($Key, -30) === '.isChargingOnOverProductionEnabled'` hatten falsche Längen (15 bzw. 34
  Zeichen nötig) und machten die jeweilige Prüfung zu totem Code — mit Testfällen wie `"52"`/`"80"`
  aufgefallen. Behoben über eine längen-unabhängige `endsWith()`-Hilfsfunktion statt erneut von Hand
  gezählter `substr()`-Längen.
- **Warum keine Introspektion zur Schema-Erkundung:** Tibbers App-API hat `__schema`/`__type`
  serverseitig deaktiviert (reproduzierbar an vier Varianten geprüft, normale Queries funktionieren
  einwandfrei) — der Weg zur Mutation lief über Dietmars eigenen Netzwerk-Mitschnitt, nicht über
  Introspektion.
- **Kein eigenes UI im Formular.** Bewusst nur als Funktion für EMS/Automationen gedacht, keine
  Formularfelder — die Zielgruppe ist Code, nicht Dietmar direkt im Instanzformular.

## Öffentlicher Vertrag: Einzelpreis zerlegen (`TIBBERGR_DecomposePrice`, seit 2.8.4)

Auslöser: EMS baut eine Rechnungsprüfung (`EMS_GetInvoiceCheck`, Soll-Ist-Abgleich). Für die
Soll-Seite braucht EMS historische Preiskomponenten (spot/beschaffung/netzentgelt/steuernAbgaben)
für vergangene Zeiträume — unser eigenes `GetPriceCurve()` liefert nur heute+morgen, wir
archivieren selbst keine historischen Rohpreise. **Live geprüft (27.08.2026): Ein unabhängiges
Drittmodul auf Dietmars Instanz ("Tibber V.2", da8ter/TibberV2, NICHT DG65) archiviert seit
mindestens Mai 2026 viertelstündlich den rohen Tibber-Endkundenpreis** — die Rohdaten für die
Rechnungsprüfung existieren also, nur nicht bei uns.

Statt selbst zu archivieren (hätte wegen der Verbund-Grundregel "kein Modul setzt ein anderes
voraus" ohnehin nicht auf Tibber V.2 zugreifen dürfen) bekommt EMS eine reine Rechenfunktion:
EMS liest den historischen Rohpreis selbst (woher auch immer) und übergibt ihn samt Zeitstempel,
wir liefern nur die Zerlegung zurück.

```php
TIBBERGR_DecomposePrice(int $id, float $PriceCtPerKwh, int $Timestamp): array
// ['contractVersion'=>'1.0', 'success'=>bool, 'error'=>string|null, 'start'=>int,
//  'price'=>float, 'vat'=>float|null,
//  'components'=>array{spot,beschaffung,netzentgelt,steuernAbgaben}|null]
```

- **Reine Wiederverwendung** von `ComputePriceComponents()` (schon in `GetPriceCurve()` im
  Einsatz) — das Minimal-Array `['price'=>$PriceCtPerKwh,'start'=>$Timestamp]` reicht, die
  Funktion braucht nur diese zwei Felder. Isoliert getestet: Summe der vier Komponenten ergibt
  exakt wieder den Netto-Eingabepreis (Formel bildet `spot` als Rest, das MUSS aufgehen).
- **Fehlt `TariffEnabled`, gibt es `success=false` statt einer Zerlegung mit unkalibrierten
  Beispielwerten** — sonst würde die Funktion für jeden Nutzer ohne aktivierte Tarifzerlegung
  stillschweigend Dietmars eigene Preisblatt-Beispielzahlen zurückliefern (Netzentgelt/
  Beschaffung/Konzessionsabgabe sind Property-Defaults, siehe 2.8.1-Fund).
- **KEINE Versionierung des Tarif-Configs.** Die Zerlegung nutzt immer die AKTUELL im Formular
  hinterlegten Werte — für einen `$Timestamp` in der Vergangenheit nur korrekt, wenn sich
  Netzentgelte/§14a/Kampagnen seither nicht geändert haben. Bewusste, mit EMS abgestimmte
  Näherung ("besser eine mit Vorbehalt korrekt eingeordnete Näherung als gar keine Soll-Seite"),
  keine echte Zeitreise durch historische Tarifstände.
- **Kein eigenes UI im Formular**, gleiche Begründung wie bei `SetVehicleSetting` — reiner
  Funktionsvertrag für EMS.

## Öffentlicher Vertrag: Demo-Preiskurve setzen (`TIBBERGR_SetDemoPriceCurve`, seit 2.8.7)

Dashboard-Anfrage (01.09.2026) für die NRG-Stack-Demo auf demo.gureth.eu: Besucher sollen zwischen
Preisszenarien (günstig/teuer/Einspeiseüberschuss) durchschalten können, auf einer isolierten
Demo-Instanz ohne echte Zugangsdaten.

```php
TIBBERGR_SetDemoPriceCurve(int $id, string $Json): array
// ['success'=>bool, 'error'=>string|null, 'slotCount'=>int]
```

- **Sicherheits-Gate über ein Property, nicht nur eine Konvention:** `DemoOverrideEnabled`
  (Formular, Default **false**) muss explizit aktiviert sein, sonst ist `SetDemoPriceCurve()`
  wirkungslos UND `GetPriceCurve()` ignoriert das gesetzte Attribut komplett. Die produktive
  Instanz #51379 hat dieses Property nie an — ein versehentlicher Aufruf auf der falschen Instanz
  kann die echte Preiskurve strukturell nicht überschreiben, nicht nur "bitte nur auf der
  Demo-Instanz benutzen".
- **Property statt Attribut für den Schalter**, bewusst abweichend vom sonstigen Muster
  (Zugangsdaten etc. sind Attribute) — hier soll der Zustand im Formular SICHTBAR sein, gerade weil
  er die reale Preislogik übersteuert. Kein verstecktes Feature.
- **`$Json` roh als String**, keine typisierten PHP-Parameter — einfacher aus einem Fremdmodul
  per `json_encode()` aufzurufen. Validiert nur minimal (jeder Slot braucht `start`+`price`),
  keine Prüfung auf lückenlose Abdeckung o. ä. — Demo-Daten müssen nicht Tibbers echtem
  Antwortformat vollständig entsprechen, nur genug für die Darstellung.
- Isoliert getestet: Gate blockiert `SetDemoPriceCurve()` bei ausgeschaltetem Override, JSON-/
  Feld-Validierung greift, `GetPriceCurve()` nimmt bei ausgeschaltetem Override garantiert den
  echten Pfad (nicht nur "meistens").

### Vertragsversionierung (Verbund-Konvention, siehe SUITE.md — Bezugsquelle unten)

Getrennt von der Modul-SemVer trägt **jeder** Vertrag ein additives `contractVersion` = "Major.Minor"
(String). Kompatibilität nur innerhalb derselben **Major**; Major NUR bei Bruch, Minor bei additiver
Erweiterung; fehlend = "1.0". Konsumenten prüfen die Mindest-Major, laufen bei Inkompatibilität
standalone weiter, deaktivieren die Kopplung und melden das **sichtbar**. Konstanten:
`CONTRACT_PRICECURVE`/`CONTRACT_TARIFFCONFIG` — beim Erhöhen nur diese anfassen.

**`contractType` (seit 2.13.0, SUITE.md „Fremdanbindung: Module anderer Autoren“):** Zusätzlich zu
`contractVersion` benennt `contractType` die Art der Quelle, damit Konsumenten (EMS) Verträge auch
ohne Kenntnis der Modul-GUID finden. Additiv (Minor-Erhöhung, kein Bruch), gleiche Platzierung wie
`contractVersion` (Liste: je Eintrag, Map: oben). Werte: `GetPriceCurve` = `'price'`,
`GetTariffConfig` = `'tariff'`, `GetFlexDevices`/`GetActiveControls` = `'flex'` (Konstanten
`CONTRACT_TYPE_*`). Das vorhandene Feld `type` (`vehicle`|`battery`) bleibt daneben unverändert.
`GetPriceCurve` trägt zusätzlich je Slot das optionale `updatedAt` (Unix, Zeitpunkt des letzten
Abrufs der Kurve = Frischemarke; fehlt der Abrufzeitpunkt, bleibt das Feld weg).
`SetVehicleSetting`/`DecomposePrice`/`SetDemoPriceCurve` sind reine Funktionen und tragen keinen
`contractType`. Kein `failsafeSec`: Tibber steuert über den eigenen Ablauf, dieses Modul schreibt
nichts auf fremde Geräte. Anleitung für andere Preismodule: `EIGENES_PREISMODUL.md` (im Repo-Wurzelordner, nicht in einem Unterordner: die Store-Prüfung scannt jeden Top-Level-Ordner als Modul-Kandidaten).

- **Mehrere Anbieter (seit 2.15.0, „NRG-Stack Stromanbieter“):** Je Instanz ein Anbieter (`Provider` =
  `tibber` | `octopus` | `ostrom`; Treiber in `libs/OctopusDE.php`/`libs/OstromDE.php`, reine Klassen mit
  eingespeister HTTP-Schicht). Der Preis ist immer der **Endpreis, wie ihn der Anbieter liefert** (ct/kWh
  brutto). Neutrales Feld **`energyNet`** = Energieanteil NETTO in ct/kWh ohne MwSt (bei Tibber = `tibberEnergy`,
  Ostrom = `netKwhPrice`; liefert der Anbieter keinen Energieanteil (Octopus), **fehlt das Feld, nie 0** -
  das EMS nimmt dann den Börsenpreis als Vergleich). `vat` (%) je Slot immer, `provider` je Slot. GUID,
  Präfix, Idents und alle Funktionen unverändert. Zugangsdaten der weiteren Anbieter nur über das
  Anmeldefenster in Attribute (SUITE.md 9l), nie in Eigenschaften. Antworten der Anbieter sind aus den
  Beschreibungen nachgebaut, nicht an echten Konten geprüft (Erprobung).
- `GetPriceCurve` = **1.3** (1.0 Basis-Kurve, 1.1 + `components`/`vat`/`tibberEnergy`/`tibberTax`, 1.2 + `contractType`, 1.3 + `provider`/`energyNet`, `vat` immer).
  **Platzierung: JE SLOT**, nicht als Top-Level-Feld — die Funktion liefert eine Liste, ein
  Top-Level-Schlüssel bräche die Iteration. Auf leerer Liste fehlt die Version (Konsument liest sie
  aus einem Slot oder aus `GetTariffConfig`). Das ist **kein Tibber-Sonderfall**, sondern die
  kanonische SUITE.md-Regel für listen-liefernde Verträge (contractVersion in jedem Eintrag, gleicher
  Wert; kein Umschlag um bestehende Listen) — ebenso bei ChargerHub/HeishaMon/MHUB. Nicht „glattziehen".
- `GetTariffConfig` = **1.3** (1.0 fixe Positionen, 1.1 + `campaigns`, 1.2 + `contractType`, 1.3 + `provider`; bei Nicht-Tibber-Anbietern `active=false` ohne Positionen) — Top-Level-Feld (Map-Rückgabe).
- `GetActiveControls` (seit 2.7.0) trägt `contractVersion`, je Eintrag (Listen-Vertrag, gleiche
  Regel wie `GetPriceCurve`) — **"2.2"** (2.2 seit 2.15.0: `managedBy` = Anbieter-Kennung `tibber` | `octopus`, Octopus meldet geplante Ladeabschnitte von Intelligent Octopus; 1.0 `deviceId` immer `0`/int, 2.0 seit 2.8.5 = echte
  Tibber-`vehicleId`/`batteryId` als string; Bruch, da Typ UND Bedeutung sich ändern; 2.1 seit 2.13.0
  + `contractType`).
- `GetFlexDevices` (seit 2.10.0) = **1.3** (1.3 seit 2.15.0 + `provider`; 1.0 Basis, 1.1 + `contractType`, 1.2 seit 2.14.0 +
  `state` (Rohwert `available`|`unavailable`|`delivering`|`unknown`), `stateReason` (Rohtext) und
  optional `updatedAt` (Unix, letzter Statusempfang)), je Eintrag. Bewusst ohne Interpretation:
  Dass Tibber eine Batterie dauerhaft steuert (Zustand `available` + `isSmartModeEnabled`, bei leerem
  `GetActiveControls()`), folgert der Konsument.
- `SetBatterySmartControl` (seit 2.17.0, `libs/BatteryControl.php`) trägt `contractVersion` = **"1.0"**,
  Top-Level-Feld: `['success','error','currentOperationMode']`; Aufruf `($id, string $BatteryId, bool
  $Enabled)`. Mutation `SetSmartControl` per App-Mitschnitt belegt (30.12.2026), Antworten
  `SMART_SELF_CONSUMPTION` (an) und `BASIC` (aus). Nur für Speicher, die Tibber selbst für das Zuhause
  meldet. **Steuerhoheit:** Bei eingeschaltetem Smart-Modus steuert Tibber den Speicher dauerhaft, auch
  wenn `GetActiveControls()` leer ist - wer einschaltet, lässt die eigene Speichersteuerung ruhen.
  Die Funktion entscheidet nichts selbst und wird vom Modul nie von sich aus aufgerufen.
- `SetVehicleSetting` (seit 2.8.0) trägt `contractVersion` = **"1.0"**, Top-Level-Feld (Map-Rückgabe,
  gleiche Regel wie `GetTariffConfig`).
- `DecomposePrice` (seit 2.8.4) trägt `contractVersion` = **"1.0"**, Top-Level-Feld (Map-Rückgabe).

### Gemeinsame Variablenprofile `NRG.*` (Verbund-Konvention) — bei uns geprüft, nichts zu migrieren

Physikalische Grundgrößen (`NRG.Watt`/`NRG.kWh`/`NRG.Ampere`/`NRG.Volt`/`NRG.Percent`/`NRG.Celsius`)
sollen modulübergreifend ein gemeinsames Profil statt je ein eigenes tragen. Geprüft (Stand 2.6.0):
Unsere einzigen selbst angelegten Profile sind `Tibber.Reward`/`Tibber.RatePerKWh`/`Tibber.PricePerKWh`
(alle **€ bzw. €/kWh** — Währungswerte, keine der sechs Grundgrößen) und `Tibber.GridRewardMode`
(Enum/Status — bleibt laut Konvention ohnehin modulspezifisch). Die tatsächlichen Watt-/kWh-Werte
(`WallboxPowerTotal`, `GridRewardEnergyEvent/Today/Month/Total` u. a.) nutzen bereits IPS' **eigene**
Systemprofile `~Watt`/`~Electricity` — nicht ein eigenes `Tibber.Watt`. Ein Wechsel auf `NRG.Watt` wäre
hier ein Rückschritt (schmälert die Kompatibilität mit der gesamten IPS-Welt auf den Verbund). Keine
Änderung vorgenommen — falls sich das mit neuen Variablen ändert (z. B. eine echte Ampere-/Volt-/
Celsius-Größe), dann `NRG.*` verwenden, nicht ein neues `Tibber.*`.

### Zugangsdaten (Verbund-Konvention, seit 2.6.0; Anmeldefenster seit 2.16.0)

Zwei Geheimnisse für Tibber (dazu die Zugänge der anderen Anbieter, siehe oben): das Grid-Rewards-App-Passwort
und der Personal Access Token der offiziellen API. Für alle gilt:

1. **Eingabe nur in Anmeldefenstern oder im Einrichtungsassistenten** (`libs/SetupAssistant.php`): Die Werte
   gehen als Parameter an `AppLogin()`/`SetPriceToken()`/`ProviderLogin()`/`AssistantCheck*()`, werden dort
   geprüft und nur bei Erfolg gespeichert. Formularfelder dafür gibt es nicht.
2. **Dauerhaft gespeichert wird ausschließlich im Attribut** (`PasswordSecret`, `PriceApiTokenSecret`,
   `Provider…`). Lesen immer über `GetPasswordSecret()`/`GetPriceApiToken()`.
3. **Kein `IPS_SetProperty`/`IPS_ApplyChanges` auf die eigene Instanz** (SUITE.md 9l). Nach einer Anmeldung
   ohne Änderung an Einstellungen läuft `ApplyRuntime()`. Die alten Eigenschaften `Password`/`PriceApiToken`
   bleiben registriert; `AdoptCredentialProperties()` übernimmt einen neuen Wert einmal (Prüfsumme), ohne
   die Eigenschaft zu leeren.
4. **Entwurf** (`AssistantDraft`): Was zu einer noch nicht gespeicherten Einstellung gehört (z. B. neuer
   Anbieter, neue E-Mail), liegt bis „Übernehmen“ im Entwurf; `AssistantAdopt()` übernimmt ihn nur, wenn er
   bestätigt wurde und zu den gespeicherten Einstellungen passt, und verwirft ihn sonst.
5. **Kein Verschlüsselungs-Anspruch**: Symcon verschlüsselt Attribute nicht. „Sicher“ heißt hier nur „nicht im
   Formular/Protokoll/Anzeigetext sichtbar“.
6. Gating-Checks (z. B. Status 201 „keine Zugangsdaten“) lesen das Attribut, nicht die Property.

## Branch-Modell: `beta` ist der aktive Entwicklungszweig

Alle DG65-Modulrepos bekommen einen einheitlichen `beta`-Zweig, damit sich neue Stände ohne
Store-Review schnell per GitHub-URL installieren lassen. **Entwicklung und Veröffentlichung
laufen künftig auf `beta`**, `main` bleibt der geprüfte, im Symcon Module Store gelistete Stand.

- „Kein Review nötig" gilt nur für Installationen per GitHub-URL (Repo-Eigentümer und sein
  Testerkreis, Modulverwaltung auf `beta` umgestellt). Fremde Nutzer über den Store beziehen
  weiterhin `main`.
- `main` wird **nicht** eigenmächtig aus `beta` nachgezogen — das entscheidet der
  Repo-Eigentümer (z. B. vor einer neuen Store-Review).
- Versionsbump/Changelog-Einträge auf `beta` normal weiterführen wie bisher.

## Regeln fürs Committen

- **Kein `git add -A`.** Nur die Dateien stagen, die man selbst geändert hat.
- **Vor dem Commit `git pull --rebase origin beta`.**
- **Vor dem Committen prüfen**, ob im Arbeitsbaum fremde Änderungen liegen (`git status`,
  `git diff`) — wenn ja, nicht mitcommitten.
- Öffentliche Funktionen (`TIBBERGR_*`) sind der Vertrag nach außen (aktuell konsumiert vom
  EMS). Signaturänderungen ankündigen; interne Umbauten sind frei, solange die Rückgabestruktur
  stabil bleibt.


## Verbund-Manifest SUITE.md — Bezugsquelle (geändert 31.08.2026)

SUITE.md liegt seit 31.08.2026 NICHT mehr in einem GitHub-Repo (die
Modul-Repos sind öffentlich, SUITE.md enthält das komplette Architektur-/
Debugging-Know-how des Verbunds — Dietmars Entscheidung). Primärquelle ist
ausschließlich die lokale Datei `/Users/dietmar/Nextcloud/Claude/SUITE.md`
auf Dietmars Maschine, versioniert in einem eigenen lokalen Git-Repo ohne
Remote. Frühere Kopien dieses Dokuments wurden zusätzlich aus der Historie
aller Modul-Repos entfernt (`git filter-repo` + Force-Push). Kein
Fallback-Link mehr — ohne lokalen Zugriff auf Dietmars Maschine ist SUITE.md
nicht einsehbar.
