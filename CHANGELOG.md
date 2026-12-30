# Changelog

## 2.17.1

- **Speicherdaten bei Tibber prüfen in Worten:** Die Meldung nennt Gründe, Zeiträume und Ertragsarten jetzt in
  der Sprache von Symcon statt mit Tibbers Bezeichnern, rundet Beträge auf zwei Stellen und gibt den Ladestand
  in Prozent an. Zeiträume ohne Werte heißen „keine Daten“. Unbekannte Gründe bleiben unverändert stehen.

## 2.17.0

- **Speicherdaten bei Tibber prüfen (nur lesen, zur Erprobung):** Meldet Tibber für das Zuhause einen Speicher
  bei Grid Rewards, gibt es im Formular die Schaltfläche „🔋 Speicherdaten bei Tibber prüfen“. Sie fragt
  Fahrplan (Laden, Entladen, Ladestand je Viertelstunde), Aktivitäten, Ertrag und Speicher-Prämien je Tag ab
  und zeigt eine Zusammenfassung. Es wird nichts verändert und keine Variable geschrieben. Die Abfragen
  gehören zur inoffiziellen App-API und sind noch an keinem Konto bestätigt.
- Neue Funktionen `TIBBERGR_ProbeBatteryData` und `TIBBERGR_GetBatteryProbe` (Rohantworten der letzten
  Prüfung als JSON, ohne Netzabfrage). Zur Fehlersuche, kein Vertrag.
- **Smart-Modus des Speichers schalten (zur Erprobung):** Neue Funktion
  `TIBBERGR_SetBatterySmartControl($id, $BatteryId, $Enabled)` für eigene Skripte und das Energie-Management,
  ohne Schaltfläche im Formular. `$BatteryId` ist die `deviceId` aus `TIBBERGR_GetFlexDevices`. **Achtung:** Bei
  eingeschaltetem Smart-Modus steuert Tibber den Speicher selbst - die eigene Speichersteuerung muss dann ruhen.
  Der Befehl gehört zur inoffiziellen App-API (aus dem Mitschnitt der eigenen App) und kann sich ändern.

## 2.16.0

- **Einrichtungsassistent** (ab Symcon 9.1): Anbieter → Anmeldung → Zuhause bzw. Konto → Prüfung. Er öffnet
  sich bei einer neuen Instanz von selbst, sonst über die Schaltfläche „🧙 Einrichtungsassistent“. Er prüft
  jede Anmeldung schon beim „Weiter“, übernimmt aber nichts vor „OK“; Einstellungen füllt er nur ins
  Formular, gespeichert wird mit „Übernehmen“. Er schreibt nur die Felder, die sich ändern, und nennt die
  Werte zusätzlich in der Abschlussmeldung. Unter Symcon 9.1 gibt es ihn nicht, sonst ändert sich dort nichts
  am Ablauf.
- **Tibber-Passwort und Zugangsschlüssel werden in Anmeldefenstern eingegeben** (wie bei Octopus und Ostrom)
  statt in Formularfeldern. Damit entfällt, dass das Modul die eigenen Eigenschaften nach der Eingabe selbst
  leerte (`IPS_SetProperty`/`IPS_ApplyChanges` auf die eigene Instanz). Gespeicherte Zugangsdaten bleiben.
  Die Eigenschaften `Password` und `PriceApiToken` bleiben für Skripte erhalten: Ein neuer Wert wird bei
  „Übernehmen“ einmal übernommen, die Eigenschaft aber nicht mehr geleert.
- Neue Funktionen `TIBBERGR_AppLogin`, `TIBBERGR_SetPriceToken` und `TIBBERGR_Assistant*` (nur fürs
  Formular, kein Vertrag).
- Prüfstand `.tools/test-assistant.php`; `check-locale.php` prüft auch `libs/SetupAssistant.php`.

## 2.15.0

- **Weitere Stromanbieter: Octopus Energy Deutschland und Ostrom (Erprobung)** und neuer Name
  **„NRG-Stack Stromanbieter“** (Anlass: Idee aus der EMS-Sitzung, 30.12.2026). Ein Modul, ein
  Anbieter je Instanz; **Tibber bleibt der Standard**, bestehende Instanzen laufen unverändert weiter.
  GUID, Präfix `TIBBERGR_`, Idents, Variablen und alle Funktionsnamen bleiben unverändert, es ist nur
  die Bezeichnung (Bibliothek, Typ-Spalte, Store-Text) neu.
  - Neue Eigenschaft `Provider` (`tibber` | `octopus` | `ostrom`) und `ProviderAccount` (Kontowahl, nur wenn
    mehrere Konten da sind). Anmeldung über ein **Anmeldefenster** (SUITE.md 9l): die Zugangsdaten stehen
    nie in einer Eigenschaft, nur in Attributen (`ProviderUser`/`ProviderSecret`), „Abmelden“ löscht sie.
  - **Octopus Energy (Kraken, GraphQL):** E-Mail/Passwort, Token ohne Präfix im Kopf, Konto automatisch,
    Preiskurve des aktiven Vertrags (dynamisch über die Prognose, Zeittarif über die Zeitregeln, sonst
    fester Preis), zusätzlich die **geplanten Ladeabschnitte von Intelligent Octopus** über
    `GetActiveControls()`/`GetFlexDevices()` (Timer 5 Minuten). Bei abgelehnter Anmeldung keine weiteren
    automatischen Versuche (Kontosperre vermeiden), erst nach neuer Anmeldung wieder.
  - **Ostrom:** Client-ID/Client-Secret (OAuth2 Client Credentials), Vertrag samt Postleitzahl, Spotpreise mit
    Steuern und Abgaben, Auflösung wie bei Tibber (`PriceResolution`: Viertelstunden, sonst Stunden).
  - Nur bei Tibber: Grid Rewards, Preiszerlegung, Wallbox, Regeln, Simulation, `SetVehicleSetting`,
    `DecomposePrice`. Andere Anbieter bekommen dafür saubere „nur Tibber“-Antworten; im Formular sind diese Teile
    ausgeblendet.
  - **Verträge, rein additiv:** `GetPriceCurve` 1.2 → **1.3** (je Slot `provider`, `vat` immer, neu **`energyNet`** =
    Energieanteil NETTO in ct/kWh; bei Tibber gleich `tibberEnergy`, bei Ostrom der Börsenpreis netto, fehlt
    er beim Anbieter, fehlt das Feld - nie 0), `GetTariffConfig` 1.2 → **1.3** (`provider`), `GetActiveControls`
    2.1 → **2.2** (`managedBy` = Anbieter-Kennung `tibber` | `octopus`), `GetFlexDevices` 1.2 → **1.3**
    (`provider`). Der Preis ist immer der Endpreis, wie ihn der Anbieter liefert.
  - Reine Börsenpreis-Anbieter (aWATTar, Rabot) sind bewusst nicht eingebunden: das deckt das Modul für den
    Börsenpreis ab.
  - Die Anbieter-Antworten sind aus den Schnittstellenbeschreibungen nachgebaut, **nicht an einem echten Octopus-
    oder Ostrom-Konto geprüft** - deshalb Erprobung, Tester gesucht.
  - Ein nicht benutzter WebSocket-Client (Elternteil) bleibt bei Octopus/Ostrom-Instanzen bestehen, er wird
    inaktiv gestellt und kann gelöscht werden.
- Neue Bausteine `libs/OctopusDE.php` und `libs/OstromDE.php` (reine Klassen, HTTP eingespeist) und Prüfstand
  `.tools/test-providers.php` (66 Prüfungen: Anfrageform, Auswertung, Anmeldeablauf, Sperre, Verträge, Formular).

## 2.14.1

- **Preiskurve: Ein kurzer Aussetzer macht aus Viertelstunden keine Stunden mehr** (Live-Fall
  08.12.2026, gemeldet von der EMS-Sitzung). Bei `PriceResolution = auto` fragt das Modul zuerst
  viertelstündlich; scheiterte diese Abfrage um 00:02 Uhr einmal, überschrieb die stündliche
  Ausweichantwort die vorhandene Viertelstundenkurve mit 24 Stundenwerten.
  - Tage ab heute, für die schon Viertelstunden gespeichert sind, bleiben unverändert; Stundenwerte
    füllen nur Tage ohne Viertelstunden. Kommt nichts Neues hinzu, bleiben Cache und Abrufzeitpunkt
    (`updatedAt`) unverändert, die Daten werden also nicht als frisch ausgegeben.
  - Eine Warnung im Protokoll je Aussetzer, eine Meldung, sobald die Viertelstunden wieder da sind
    (neues Attribut `PriceFallbackActive`). Reine Stundentarife verhalten sich wie bisher, ohne Warnung.
  - Die erzwungenen Auflösungen („viertelstündlich“/„stündlich“) sind unverändert.
- Neuer Prüfstand `.tools/test-price-resolution.php` (13 Prüfungen; gegen den Stand 2.14.0 schlagen
  7 an).

## 2.14.0

- **`TIBBERGR_GetFlexDevices` 1.1 → 1.2: Zustand je Gerät, rein additiv** (Auftrag „Rückfallebene,
  wenn Tibber den Hausakku steuert“, EMS-Sitzung 05./06.12.2026, Feldnamen mit EMS abgestimmt). Anlass:
  Tibber steuert den GoodWe-Speicher seit 05.12. dauerhaft (Zustand `available`, Smart-Modus an), ohne
  dass `GetActiveControls()` etwas liefert - der Eintrag dort bedeutet bewusst „liefert jetzt“. Neu je
  Eintrag, ohne Interpretation:
  - `state`: Rohwert des Tibber-Zustandstyps, `available` | `unavailable` | `delivering` | `unknown`.
  - `stateReason`: Rohtext (`kind`, `reasons` kommagetrennt bzw. `reason`).
  - `updatedAt` (optional): Unix-Zeitpunkt des letzten echten Statusempfangs (Frischemarke, neues
    Attribut `LastRealStatusAt`); fehlt, wenn noch kein Status empfangen wurde.
  `isSmartModeEnabled` und `make` gab es schon und bleiben unverändert. `GetActiveControls()` ist
  unverändert.
- **Nicht enthalten:** Eine Funktion zum Umschalten des Batterie-Smart-Modus. Sie ist nicht belegt (die
  öffentliche Schema-Referenz kennt keine Batterie-Mutation, die Data API ist rein lesend, die
  Schema-Abfrage der App-Schnittstelle ist abgeschaltet); sie bräuchte einen Netzwerk-Mitschnitt der
  Tibber-App.
- `.tools/test-contracts.php` um die neuen Felder erweitert (24 Prüfungen).

## 2.13.1

- **Preiskurve: Laden der Zuhause-Liste sagt jetzt, woran es liegt** (Anwenderbericht aus dem
  EMS-Forumsthread, 02.12.2026). Lehnt Tibber den Zugangsschlüssel ab, antwortet die API mit HTTP 200
  und `errors` („invalid token“, `UNAUTHENTICATED`). Das Modul speicherte diese Antwort als Liste und
  meldete nur „Kein Zuhause gefunden“. Jetzt:
  - Meldung und Formularzeile unterscheiden abgelehnten Schlüssel (mit Tibbers Text), Verbindungs-
    oder HTTP-Fehler, gültigen Schlüssel ohne Zuhause, anderen Fehler und unerwartete Antwort. Der
    Grund steht im neuen Attribut `PriceHomesError`.
  - Eine zum selben Schlüssel gehörende gute Liste bleibt bei einem Fehler stehen; eine Liste eines
    anderen Schlüssels wird verworfen. Der Schlüssel gilt erst nach Erfolg als abgefragt, ein
    erneutes Übernehmen versucht es also wieder.
  - Beim Einfügen mitkopierte Leerzeichen und Zeilenumbrüche im Zugangsschlüssel werden entfernt;
    eine reine Leereingabe überschreibt den gespeicherten Schlüssel nicht.
- **Typ-Spalte:** Die `locale.json` beider Module trägt den lesbaren Modulnamen (SUITE.md „Typ-Spalte:
  lesbarer Modulname über locale.json“); `module.json` bleibt unverändert.
- Neuer Prüfstand `.tools/test-price-homes.php` (16 Prüfungen); `check-locale.php` kennt die
  Modulnamen als gewollte Einträge.

## 2.13.0

- **Verträge beschreiben sich selbst: neues Feld `contractType`** (SUITE.md „Fremdanbindung: Module
  anderer Autoren“, Rundschreiben EMS 20.11.2026). Konsumenten wie das EMS finden Verträge damit
  auch ohne Kenntnis der Modul-GUID. Rein additiv, nur Minor-Erhöhung, die Major bleibt je Vertrag
  gleich:
  - `TIBBERGR_GetPriceCurve` **1.2**: `contractType = 'price'`, je Slot (Listen-Vertrag, wie
    `contractVersion`; auch bei der Demo-Preiskurve). Dazu das optionale Feld `updatedAt` (Unix-
    Sekunden): Zeitpunkt des letzten Abrufs der Kurve bei Tibber, als Frischemarke für Konsumenten
    (Wunsch EMS). Fehlt der Abrufzeitpunkt, bleibt das Feld weg, es wird nichts erfunden.
  - `TIBBERGR_GetTariffConfig` **1.2**: `contractType = 'tariff'`, oben (Map-Vertrag).
  - `TIBBERGR_GetFlexDevices` **1.1** und `TIBBERGR_GetActiveControls` **2.1**:
    `contractType = 'flex'`, je Eintrag. Das vorhandene Feld `type` (`vehicle`|`battery`) bleibt
    unverändert daneben.
  - Ohne `contractType` bleiben die reinen Funktionen `SetVehicleSetting`, `DecomposePrice` und
    `SetDemoPriceCurve`. Kein `failsafeSec`: Das Modul schreibt nichts auf fremde Geräte.
- **Neu: `EIGENES_PREISMODUL.md`** (Repo-Wurzel, deutsch und englisch): kurze Anleitung zum
  gemeinsamen `price`-Vertrag für Autoren anderer Preismodule (Referenz: `TIBBERGR_GetPriceCurve`
  und `SPOT_GetPriceCurve`). Bewusst nicht in einem Unterordner: Die Store-Prüfung scannt jeden
  Top-Level-Ordner als Modul-Kandidaten.
- Neuer Prüfstand `.tools/test-contracts.php` (17 Prüfungen; gegen den Stand 2.12.0 schlagen die
  Prüfungen zu `contractType` und `updatedAt` an).

## 2.12.0

- **Store-Punkt 29 / 19: Archivierung nur auf Klick** (Symcon-Review Dashboard 19645 und weitere:
  „Logging liegt in der Hoheit des Benutzers“). Das Datenmodul schaltete die Archivierung der
  Preisvariable bisher selbst ein, sobald das Häkchen „Preisverlauf archivieren“ gesetzt war
  (in `ApplyChanges`/beim Preisabruf). Jetzt gibt es statt des Häkchens den Knopf
  „📈 Archivierung des Preises einschalten“ (`TIBBERGR_EnableArchiving()`) mit sichtbarer
  Rückmeldung und aktualisierter Statuszeile. Er schaltet nur ein, nie aus. Eine schon laufende
  Archivierung bleibt bestehen (nichts wird zurückgenommen). Die Property `ArchivePrice` bleibt
  als Altlast registriert (keine Migration nötig), wirkt aber nicht mehr.
- **Store-Punkt 27: Kachel gleicht die Datenquelle nicht mehr in `ApplyChanges` ab.** Beim Neuladen
  von Modulen kann die Datenmodul-Instanz noch nicht geladen sein; die Kachel hatte dann kein
  Abonnement und blieb auf „Keine Quelle“, bis jemand übernahm. Neu: `ApplyChanges` plant nur den
  Timer `SourceSync` (1 s, öffentlich `TGRTILE_SourceSync()`); der Abgleich (Quelle bestimmen, auf
  Variablen lauschen, Status setzen, Kachel aktualisieren) läuft dort und beim Kernelstart
  (`KR_READY`) und wiederholt sich bei fehlender Quelle bis zu 12-mal im Abstand von 10 s.
- Neuer Prüfstand `.tools/test-review-27-29.php` (18 Prüfungen; gegen den Stand 2.11.1 schlagen die
  27er-Prüfungen an).
- Hinweis „📈 Archivierung“ im Neu-Panel des Datenmoduls.

## 2.11.1

- **Datenmodul verbindet sich im Fehlerstatus selbst neu** (SUITE.md Stolperstein 27, Fund
  EEBUSGateway 10.11.2026, Anfrage EMS; Vorbild RoboHub 0.36.1). Bisher behandelte der `MessageSink`
  nur Elternstatus 102 und 104. Ging der WebSocket-Client nach einem fehlgeschlagenen Neuverbinden in
  einen Fehlerstatus (≥ `IS_EBASE`), blieb die Instanz getrennt, bis jemand das Modul neu anwendete:
  der Wächter war nur an die erste `next`-Nachricht gebunden, der Relogin-Takt stand nach dem
  zweiten Aufruf auf 0.
  - Neuer Takt-Timer `WsReconnect` (öffentlich `TIBBERGR_WsReconnect()`): im Fehlerstatus wird der
    Client aus und mit frischer Konfiguration (neuer Zugangsschlüssel) wieder an geschaltet.
    Wartezeit 5/10/20 … s, höchstens 5 min; nur der erste Abbruch wird als Warnung protokolliert,
    nach dem Wiederverbinden einmal „nach n Versuch(en) wiederhergestellt“. Zähler (Attribut
    `WsFehler`) geht bei `IS_ACTIVE` zurück.
  - Steht der Client schon beim Start (`KR_READY`) oder beim Übernehmen im Fehlerstatus, plant das
    Modul selbst einen Versuch.
  - Wächter: wird jetzt schon beim Verbindungsaufbau (5 min) und nach einem Neuverbinden aus der
    Relogin-Sequenz scharf gestellt, nicht mehr nur an einer `next`-Nachricht; jede `next` setzt ihn
    wie bisher auf 60 s.
  - Der Zähler `WTCounter` entfällt als Begrenzer: Er wurde im zweiten Relogin-Durchlauf immer
    zurückgesetzt und griff nie. Das Attribut bleibt als Altlast registriert (keine Migration nötig).
  - Neuer Prüfstand `.tools/test-reconnect.php` (21 Prüfungen, mit Gegenprobe gegen den Stand 2.11.0:
    7 Fehlschläge).
- Hinweis „🔧 Verbindung …“ im Neu-Panel des Datenmoduls.

## 2.11.0

- **Zweisprachig Deutsch/Englisch** (SUITE.md Punkt 9, Store-Checkliste 25–29, Auftrag Dietmar
  07.11.2026) in beiden Modulen: Konfigurationsformular, Status-/Hinweistexte, Vertragsmeldungen und
  die Kachel (Regelliste und Regel-Editor) folgen der Symcon-Sprache. Quelltexte sind jetzt Englisch,
  `locale.json` (je Modul) trägt die deutsche Übersetzung; Formular-Beschriftungen übersetzt die
  Konsole selbst, Texte mit Werten laufen über `Translate()` + `sprintf()`. Idents, Eigenschaften,
  Funktionsnamen und Vertragsschlüssel sind unverändert (Migrationsvergleich ohne Fund).
  `SendDebug`-Meldungen bleiben bewusst deutsch.
- **Kachel:** Die Texte des Regel-Editors (vorher fest in `module.html`) kommen als Tabelle `ui` aus
  dem Modul. Die Tabelle wird gepuffert (Buffer `UiTexts`) und nur bei Sprachwechsel neu aufgebaut,
  damit nicht bei jedem Kachel-Update hunderte `Translate()`-Aufrufe die `locale.json` lesen
  (Stolperstein 24).
- **Datenmodul:** Die Vorbelegung der Kampagnen-Zeile („Tibber base fee discount“) ist sprachabhängig;
  bestehende Instanzen behalten ihre Einträge. `CurrentPriceLevel` und die Regelbeschreibungen
  („If … → …“) werden in der Systemsprache ausgegeben.
- **Namensregel:** „IP-Symcon“ wurde in allen Texten durch „Symcon“ ersetzt.
- Neuer Prüfstand `.tools/check-locale.php`: jeder Text im Code und in `form.json` hat einen Eintrag in
  `locale.json`, Quelltexte sind Englisch, Platzhalter stimmen überein, keine verwaisten Einträge.
- `README.en.md` ergänzt.
- Hinweis: Die Sprachregel „alles Nutzersichtbare auf Deutsch“ aus `CLAUDE.md` gilt für die
  deutsche Anzeige weiter (jetzt über `locale.json`), nicht mehr für die Quelltexte.

## 2.10.0

- **„🪟 Formular: Aufbau“ in beiden Modulen** (SUITE.md 3a, Auftrag Dietmar 29.10.2026, Referenz
  Batteriewächter): Je Fachpanel wählt der Nutzer „Aufgeklappt“, „Zugeklappt“ oder „🙈 Ausgeblendet“
  und eine Position 1–99, kein Haken = Standard (Vorrang bei Widerspruch: ausgeblendet vor
  zugeklappt vor aufgeklappt). Ausgeblendet heißt `visible: false`, die Werte bleiben erhalten und
  wirken weiter; die Caption nennt die Zahl ausgeblendeter Bereiche. Datenmodul: Preiskurve, Tarif &
  Netzentgelt, Wallboxen, Automationen, Simulation, Demo-Modus. Kachel: Statusfarben, Flächen & Text,
  Simulations-Schaltflächen, Automationen anzeigen, Schrift. Fest bleiben oben Zweck/Neu/Dokumentation
  und unten Forum/Über dieses Modul. Neue Property `FormLayout` (String, Standard `[]`), neuer
  Aufruf `TIBBERGR_ResetFormLayout()` bzw. `TGRTILE_ResetFormLayout()` für „Auf Standard
  zurücksetzen“ (nur im offenen Formular, keine Selbstpersistenz). Stabile Schlüssel sind die
  `name`-Felder der Fachpanels in `form.json`; unbekannte oder neue Schlüssel fallen auf Standard
  zurück. Das Formular bleibt aus `form.json` gelesen, die Fachpanels tauschen nur untereinander die
  Plätze, freistehende Felder dazwischen (Zugangsdaten, Quelle) bleiben, wo sie sind.
  Prüfstand `.tools/test-formlayout.php` (57 Prüfungen am ausgelieferten Formular-JSON beider Module:
  Reihenfolge, Aufklapp-Zustand, `visible: false`, Rückfall bei unbekanntem Schlüssel/kaputtem JSON,
  Positionsgrenzen, Gleichstand, Reset).
- **Kachel: „🆕 Neu in dieser Version“** (bisher bewusst ohne, weil es an der Kachel nichts Eigenes zu
  vermelden gab): Formular-Aufbau und die Quellen-Anzeige aus 2.9.1/2.9.4. Neues Attribut `SeenNews`,
  neuer Aufruf `TGRTILE_AckNews()`.
- `library.json`: `date` aktualisiert.

## 2.9.4

- **Lizenz-Verknüpfung zeigt auf `main`** statt auf `ems-integration` („🧡 Über dieses Modul“, Knopf
  „Lizenztext ansehen“, beide Module). Hintergrund: Alle Betas sind jetzt Stable, `main` trägt seit
  2.9.3 den PolyForm-Text, der Branch `ems-integration` entfällt und würde sonst einen toten Link
  hinterlassen. `library.json`: `date` aktualisiert. Keine Funktionsänderung.

## 2.9.3

- **`library.json`: `date` gesetzt** (war überall 0): Dietmars Store-Prüfung „Prüfe auf aktuellen
  Stand“ meldete Tibber Grid Rewards (beta) als nicht aktuell, obwohl Store und Repo beide 2.9.2
  Build 71 hatten. Die Module, die nicht gemeldet wurden, tragen alle einen echten Unix-Zeitstempel.
  Ursache ist damit wahrscheinlich, aber nicht belegt; ob die Meldung nach diesem Release
  verschwindet, wird im Store geprüft. Künftig bei jedem Release `date` auf die Unix-Zeit des
  Veröffentlichungstags setzen. Keine Funktionsänderung.

## 2.9.2

- **Neu: `TIBBERGR_GetFlexDevices()`** (EMS-abgestimmt, 02.10.2026): Öffentlicher Vertrag,
  contractVersion '1.0', liefert ALLE bei Tibber für Grid Rewards registrierten Fahrzeuge/
  Speicher - unabhängig vom aktuellen Zustand. Ergänzt bewusst `GetActiveControls()`, das NICHT
  geändert wurde (zeigt weiterhin nur GERADE aktiv liefernde Geräte - bestehende Konsumenten
  verlassen sich auf "Eintrag = liefert jetzt"). Je Gerät: `type` ('vehicle'|'battery'),
  `deviceId` (dieselbe Tibber-UUID wie bei `GetActiveControls()`), `name`, `make`,
  `isPluggedIn`/`isSmartChargingEnabled` (nur `vehicle`, sonst `null`), `isSmartModeEnabled` (nur
  `battery`, sonst `null`) - bewusst Tibbers eigene, getrennte Felder übernommen statt zu einem
  gemeinsamen Flag zusammengefasst, da an keiner echten Batterie verifiziert ist, ob "Smart
  Charging" und "Smart Mode" dieselbe Bedeutung haben.
  Gedacht als Grundlage für EMS' Wallbox-Konfiguration (Dropdown "Tibber-Fahrzeug", Anzeige
  "name (make)", Wert `deviceId`) - die Zuordnung bleibt dort eine einmalige, vom Nutzer
  bestätigte Auswahl, KEIN automatischer Namensabgleich (siehe MigrationsHubs eigene Lehre: Match
  nie über den Namen). Isoliert gegen das echte `module.php` geprüft (9 Fälle: leer, ein/zwei
  Fahrzeuge unabhängig vom Liefer-Zustand, Batterie, ungültige Einträge, Regressionsschutz für
  `GetActiveControls()`).

## 2.9.1

- **Kachel: Statuszeile zur Datenquelle** (SUITE.md „Verbund-Verbindungen im Formular sichtbar
  machen", EMS-Auftrag 21.09.2026): Der statische Satz „Die Datenquelle wird automatisch erkannt,
  wenn es genau eine … gibt" sagte nicht, ob es geklappt hat. Jetzt berechnet `GetConfigurationForm()`
  live eine Zeile: ✅ verbunden mit Instanz-ID/Name, ob automatisch erkannt oder manuell gewählt, und
  den übernommenen Werten (Status, Grid-Reward-Modus, Anzahl Flex-Geräte, Quelle: Variablen der
  Instanz); ⚠️ Instanz nicht aktiv (Werte evtl. veraltet), mehrere Instanzen ohne Auswahl (mit
  Auswahlhinweis) oder gewählte Instanz existiert nicht mehr; ℹ️ keine Instanz gefunden (Kachel zeigt
  dann „Keine Quelle gewählt"). Das Label wird rekursiv über alle `items` gesucht. Am ausgelieferten
  Formular-JSON in allen Zuständen geprüft (echtes `module.php` + `form.json`).
- **Automatisch ermittelte Werte ersetzen das Eingabefeld** (SUITE.md „Wert kommt automatisch",
  EMS-Auftrag 21.09.2026): Liefert eine automatische Verbindung einen Wert, wird das Feld
  ausgeblendet und stattdessen eine Zeile „🔗 …" mit Wert und Quelle gezeigt; eigene Angabe bleibt
  sichtbar („✏️ …", Vorrang), sonst ℹ️/⚠️ mit sichtbarem Feld. Der automatische Wert wird nie ins
  Feld geschrieben. Kachel: genau eine TibberGridReward-Instanz erkannt und keine gewählt →
  Auswahl aus, „🔗 Quelle: #ID Name". Datenmodul „Zuhause für die Preiskurve": hat der Zugang genau
  ein Zuhause und ist keins gewählt → Feld aus, „🔗 Zuhause für die Preiskurve: … (automatisch:
  einziges Zuhause dieses Zugangs)"; „Preis-Zuhause-Liste neu laden" zieht Zeile und Sichtbarkeit im
  offenen Formular nach.
  **Verhaltensänderung, bewusst:** Das Datenmodul schrieb das einzige Preis-Zuhause bisher per
  `IPS_SetProperty` + `IPS_ApplyChanges` in die eigene Property (Selbstpersistenz, dazu ein
  rekursives ApplyChanges). Das entfällt: `EffectivePriceHomeId()` liefert die eigene Auswahl, sonst
  das einzige Zuhause zur Laufzeit; die Property bleibt '0'. Bestehende Instanzen mit bereits
  gespeichertem Zuhause zeigen es als „✏️ eigene Auswahl", Verhalten unverändert. Am ausgelieferten
  Formular-JSON beider Module geprüft (Zustände: ein/zwei/kein Zuhause bzw. Instanz, eigene Wahl,
  gelöschte Wahl, kein Token, Live-Push), `IPS_SetProperty`/`IPS_ApplyChanges` werden nicht mehr
  aufgerufen. Die 🔗-Zeilen (Kachel-Quelle, Preis-Zuhause) werden grün dargestellt (Label-`color`
  0x2E8B3D, im Live-Push mitgesetzt, sonst -1 = Standardfarbe), ✏️/ℹ️/⚠️ in Standardfarbe.
- **Toten SWITCH-Presentation-Zweig entfernt** (SUITE.md 9i, Tessie-Fund, EMS-Rundmeldung
  15.09.2026): `GetTargetValueOptions()` versuchte bisher, `CAPTION_ON`/`CAPTION_OFF` von einer
  `VARIABLE_PRESENTATION_SWITCH`-Presentation einer fremden Zielvariable zu lesen — diese
  Parameter existieren dort laut SDK-Doku gar nicht, der Zweig griff also nie (kein Bruch,
  reiner Dead Code). Eigener Ein/Aus-Klartext an einem Schalter läuft technisch über
  `VARIABLE_PRESENTATION_ENUMERATION`, das deckt der bestehende Zweig bereits ab. Tibber SETZT
  an keiner Stelle eigene Presentations (`IPS_SetVariableCustomPresentation`), das angekündigte
  künftige harte Abbrechen bei ungültigen Parametern betrifft uns also nicht zusätzlich.

## 2.9.0

- **Verbund-Formular-Konvention nachgezogen** (SUITE.md "Einheitliche Formular-Optik",
  EMS-Auftrag 14.09.2026, Referenzimplementierung MeterHub): Beide Module (Datenmodul + Kachel)
  bekommen jetzt „👋 Wozu dieses Modul?" (ganz oben, einmalig dismissible) und „💬 Feedback im
  Symcon-Forum" (ganz unten, einmalig dismissible, Platzhalter-Verknüpfung — Thread noch nicht
  veröffentlicht). Das Datenmodul bekommt zusätzlich „🆕 Neu in dieser Version" (pro Version
  erneut dismissible) mit den nutzerrelevanten Änderungen seit 2.7.0 (Abfahrtszeit/Ladeziel
  setzen, Rechnungsprüfung, Demo-Modus, echte deviceId, Datumsformat). Bei der Kachel bewusst
  KEIN News-Panel — an ihr selbst gab es zuletzt nichts eigenständig Neues zu vermelden.
  Isoliert getestet: Panel-Sichtbarkeit bei frischer Instanz/nach Bestätigung/bei
  Versionswechsel, Reihenfolge im Formular.
- **„📖 Dokumentation & Hilfe" nachgezogen** (EMS-Auftrag 14.09.2026, zweite Prüfrunde vor dem
  Store-Launch): Versionsnummer steht jetzt als Text im Panel (bisher nirgends sichtbar, siehe
  Verbund-Konvention „hier, nicht im News-Panel, gehört die Versionsnummer hin"). Drei neue
  Abschnitte ergänzt, die seit 2.8.x fachlich existierten, aber in der dauerhaften Doku fehlten:
  Abfahrtszeit/Ladeziel (`TIBBERGR_SetVehicleSetting`), Rechnungsprüfung/Tarifzerlegung
  (`TIBBERGR_DecomposePrice` + Zusammenspiel mit dem Panel „🧾 Tarif & Netzentgelt") und
  Demo-Modus. Panel „🎭 Demo-Modus" bekommt zusätzlich den 🆕-Präfix in der Caption (war neu in
  2.9.0, stand aber nur im News-Panel, nicht am Panel selbst).
- **„🧡 Über dieses Modul"-Panel ergänzt** (SUITE.md Punkt 5, EMS-Auftrag 14.09.2026, Wortlaut
  „Variante A" verbundweit identisch, Referenz MeterHub): Lizenzhinweis (PolyForm Noncommercial
  1.0.0), Link zum Lizenztext, Kontakt für gewerbliche Nutzung, PayPal-Spendenlink. Bewusst NICHT
  dismissible, ganz unten nach dem Forum-Hinweis, standardmäßig eingeklappt. `LICENSE_URL` zeigt
  auf `ems-integration` (dort steht der aktuelle PolyForm-Text; `main` trägt noch die alte
  MIT-Lizenz aus 2.0.0 – vor Augen behalten und nachziehen, sobald das Modul selbst auf `main`
  promotet wird).
- **Echter Forum-Thread gefunden, Platzhalter ersetzt:** Der Thread existierte bereits
  ([„[Modul] Tibber Grid Rewards – Grid-Reward-Signal & Wallbox-/EMS-Aufbereitung für
  IP-Symcon"](https://community.symcon.de/t/modul-tibber-grid-rewards-grid-reward-signal-wallbox-ems-aufbereitung-fuer-ip-symcon/143996),
  Juni/Juli 2026, unter dem alten Namen/Repo) – EMS' erste Auskunft „nur InverterHub hat einen
  Thread" war eine Fehlsuche. `FORUM_THREAD_URL` in beiden Modulen zeigt jetzt dorthin, der
  „⚠️ Platzhalter"-Warnhinweis im Forum-Panel entfällt entsprechend. Ein Update-Beitrag für den
  Thread (Umbenennung, neue Funktionen seit v1.15.0) ist entworfen, Veröffentlichung liegt bei
  Dietmar.

## 2.8.16

- **Temporärer Debug-Endpunkt `TIBBERGR_DebugVehicleQuery()` wieder entfernt**, wie in jedem
  Zwischen-Commit zugesagt (2.8.8/2.8.12–2.8.15). Untersuchung abgeschlossen, Ergebnis: Tibbers
  `me.vehicle(id).charging.progress` liefert `cost`/`energy`/`speed` der aktuellen/letzten
  Ladesession, aber KEIN eigenes `reward`/`savings`/`averagePrice`-Feld (live per
  GraphQL-Validierungsfehler bestätigt, keine Vermutung). Die dabei angelegte Debug-Variable
  "DEBUG: Vehicle Query Result" kann manuell im Objektbaum gelöscht werden (harmloser Rest,
  keine Funktion mehr dahinter).

## 2.8.15

- **TEMPORÄR (Fortsetzung von 2.8.8/2.8.12/2.8.13/2.8.14, wird nach Abschluss wieder entfernt):**
  `TIBBERGR_DebugVehicleQuery()` fragt jetzt nur noch die bestätigt gültigen Felder ab
  (`charging.progress.{cost,energy,speed}`). Dritter Live-Test bestätigte: Die VehicleId war die
  ganze Zeit korrekt (identisch mit der Grid-Rewards-`vehicleId`) — der vorherige HTTP-400-Fehler
  kam ausschließlich von sechs geratenen, laut Tibbers eigener Fehlermeldung ungültigen
  Zusatzfeldern (`reward`/`savings`/`averagePrice`/`priceLevel`/`socAtStart`/`currency` existieren
  nicht auf `ChargingProgressAndPlanType`).

## 2.8.14

- **TEMPORÄR (Fortsetzung von 2.8.8/2.8.12/2.8.13, wird nach Abschluss wieder entfernt):**
  `TIBBERGR_DebugVehicleQuery()` schreibt das Ergebnis zusätzlich in eine eigens angelegte
  Debug-Variable (`DebugVehicleQueryResult`). Der Dialog "Instanzfunktionen ausführen" in der
  Konsole zeigt bei dieser Aktionsart keinen sichtbaren Rückgabewert an (mehrfach live
  bestätigt) — die Variable lässt sich stattdessen in Ruhe im Objektbaum ablesen.

## 2.8.13

- **TEMPORÄR (Fortsetzung von 2.8.8/2.8.12, wird nach Abschluss wieder entfernt):**
  `TIBBERGR_DebugVehicleQuery()` nutzt jetzt einen eigenen, unbeschnittenen Roh-Request statt
  der produktiven `HttpPost()` — die kürzt Fehlerantworten für den Debug-Log auf 500 Zeichen
  und verwirft den vollständigen Body bei HTTP≥400 komplett (gibt `null` zurück). Der zweite
  Live-Test lieferte einen echten GraphQL-Validierungsfehler ("Cannot query field ... on type
  ChargingProgressAndPlanType"), der dadurch abgeschnitten war. `HttpPost()` selbst bleibt
  unverändert (produktives Verhalten, kein Bezug zu diesem Debug-Fund).

## 2.8.12

- **TEMPORÄR (Fortsetzung von 2.8.8, wird nach Abschluss wieder entfernt):**
  `TIBBERGR_DebugVehicleQuery()` fragt jetzt zusätzlich `me.myVehicles.vehicles{id,title}` ab.
  Erster Live-Test (14.09.2026) mit der Grid-Rewards-eigenen `vehicleId` ergab "Vehicle not
  found" bei `me.vehicle(id)` — offenbar ein anderer ID-Namensraum als die Grid-Rewards-
  Subscription liefert. Die Fahrzeugliste soll die dort tatsächlich erwartete ID zeigen.

## 2.8.11

- **Fix (Store-Checkliste Punkt 9, eigener Fund beim vollständigen Durchgang gegen SUITE.md):**
  Sechs `Translate()`-Aufrufe in `UpdateHomes()`/`UpdatePriceHomes()` (aus 2.8.2) hatten deutsche
  statt englische Quellstrings — bricht die Übersetzung auf einem englischsprachigen System
  (`Translate()` übersetzt VON Englisch, ein deutscher Quellstring hat dort keinen Treffer und
  würde unübersetzt als deutscher Text erscheinen). Auf englische Quellstrings umgestellt,
  passende `locale.json`-Einträge ergänzt. Zusätzlich den Bestätigungstext des
  "Übernehmen erzwingen"-Buttons (2.8.3) von einem fest verdrahteten deutschen Literal auf
  `$this->Translate()` umgestellt (neue Methode `ApplyChangesConfirmation()`).
  - Systematisch nachgeprüft: jeder `Translate()`-Aufruf in beiden Modulen hat jetzt eine
    passende `locale.json`-Übersetzung (0 offene Lücken, automatisiert abgeglichen).
- **Vollständiger Durchgang gegen die SUITE.md-Store-Checkliste** (Anstoß: InverterHub/Dietmars
  Store-Reife-Zeitrahmen). Punkte 1–12 einzeln gegen den echten Code geprüft, nicht nur aus dem
  Gedächtnis: 1/2/3/4/5/6/7/8/9c/9d/10/11a bereits konform bzw. nicht anwendbar, 9 (dieser
  Eintrag) und 9b (2.8.9) waren die einzigen echten Funde.

## 2.8.10

- **Fix (zwei Live-Abstürze, gefunden von Dashboard im Systemlog, 13.09.2026): `TypeError` bei
  Modul-Reload.** Gleiche Fehlerklasse wie 2.8.6, diesmal an zwei weiteren Stellen real
  aufgetreten: (1) `TIBBERGR_GetDataActions()` (von der Kachel aufgerufen) →
  `json_decode(false, true)` → TypeError, weil `ReadPropertyString('DataActions')` während eines
  Modul-Reloads `false` statt eines Strings liefert. (2) In der Kachel `ColorHex(false, ...)` →
  TypeError, weil `ReadPropertyInteger('ColorActive')` ebenso `false` liefern kann.
  - **Generische Lösung statt Einzelfixes**: Beide Module bekommen `ReadPropertyStringSafe()`/
    `-IntegerSafe()`/`-FloatSafe()`/`-BooleanSafe()` (und im Datenmodul zusätzlich die
    `Attribute`-Pendants) — dünne `(TYPE)`-Cast-Wrapper um die SDK-Methoden. ALLE
    Property-/Attribut-Lesezugriffe in beiden Dateien wurden auf die Safe-Varianten umgestellt
    (über 100 Stellen im Datenmodul), nicht nur die zwei konkret aufgefallenen — dieselbe
    Fehlerklasse hätte sonst an jeder anderen Stelle jederzeit erneut zuschlagen können.
  - **Zusätzlich, zweite Sicherheitsebene** (bewährtes Muster aus der Dashboard-Sitzung, dort
    identisches Absturzbild): `MessageSink()` in beiden Modulen ignoriert Nachrichten jetzt, wenn
    der Kernel noch nicht bereit ist oder die Instanz gerade nicht existiert
    (`IPS_GetKernelRunlevel() !== KR_READY || !IPS_InstanceExists(...)`), zusätzlich mit
    try/catch um die eigentliche Verarbeitung.
  - Isoliert getestet: beide gemeldeten Absturzszenarien liefern jetzt einen sicheren Fallback
    (leere Regel-Liste bzw. `#000000`) statt eines Fatal Errors; Normalfall unverändert korrekt.

## 2.8.9

- **Nutzersichtbare Datumsformate auf TT.MM.JJJJ umgestellt** (Verbund-Regel 9b, SUITE.md,
  Dietmars Wunsch, 13.09.2026): Die Kampagnen-Felder „Gültig von"/„Gültig bis" im Panel
  „🧾 Tarif & Netzentgelt" zeigten bislang „YYYY-MM-DD" — jetzt „TT.MM.JJJJ". Keine Code-
  Änderung an der Auswertung nötig: `strtotime()` liest beide Formate ("30.11.2027" wie
  "2027-11-30") nachweislich identisch korrekt ein (isoliert getestet), bestehende
  Kampagnen-Einträge im alten Format bleiben also ohne Migration gültig. Vorbelegter
  Kampagnen-Beispieleintrag ebenfalls auf das neue Format umgestellt.
- Ein Docblock-Kommentar mit ASCII-Ersatzschreibweise (waehrend/ueber/Rueckgabetyp) auf
  echte Umlaute korrigiert (Regel 9b gilt streng genommen nur für nutzersichtbaren Text,
  aber Konsistenz mit dem Rest der Datei).

## 2.8.8

- **TEMPORÄR (wird nach Abschluss der Untersuchung wieder entfernt, analog 2.7.1):**
  `TIBBERGR_DebugVehicleQuery(string $VehicleId): string` — reine Probeabfrage, ob Tibbers
  App-API über `me.vehicle(id).charging.progress` weitere, bislang unbekannte Felder liefert
  (Reward/Ersparnis/Durchschnittspreis/SoC-bei-Sitzungsstart, EMS-Anfrage 10.09.2026 nach einem
  Tibber-App-Screenshot). Direkt bei Dietmar rückbestätigt vor dem Bauen. Anders als die frühere
  `DebugAppApiQuery()` nimmt diese Funktion keinen freien Query-Text entgegen, nur die (escapte)
  VehicleId — die Abfrage selbst ist fest hinterlegt.

## 2.8.7

- **Neu: `TIBBERGR_SetDemoPriceCurve()`** — setzt eine manuelle Preiskurve für Vorführzwecke
  (Dashboard-Anfrage, NRG-Stack-Demo auf demo.gureth.eu: Besucher schalten zwischen Preisszenarien
  günstig/teuer/Einspeiseüberschuss durch). Neues Formular-Häkchen `DemoOverrideEnabled` (Default
  **aus**) als Sicherheits-Gate: Ohne aktives Häkchen ist die Funktion wirkungslos UND
  `GetPriceCurve()` ignoriert die gesetzten Demo-Daten komplett — die produktive Instanz kann
  dadurch strukturell nicht versehentlich mit Demo-Werten überschrieben werden. Isoliert getestet
  (Gate-Verhalten, JSON-/Feldvalidierung, garantierter echter Pfad bei ausgeschaltetem Override).

## 2.8.6

- **Fix (Live-Absturz, gefunden von OCPPHub im Systemlog, 31.08.2026): `TypeError` in
  `GetPriceApiToken()`/`GetPasswordSecret()`.** Beide waren mit strikter Rückgabetyp-Deklaration
  `: string` versehen, gaben aber `$this->ReadAttributeString(...)` ungecastet zurück -
  `ReadAttributeString()` liefert `false` statt eines Strings, wenn das Attribut (noch) nicht
  registriert ist (z. B. während eines Kernel-/Modul-Reloads, bevor `Create()` durchgelaufen ist).
  Das riss jeden Aufrufer der Kette mit einem Fatal Error mit - konkret beobachtet:
  `GetPriceApiToken()` → `GetPriceCurve()` → Dashboards `PVMonitor` stürzte kurz danach ebenfalls ab
  (`json_decode` auf `false`). Fix: `(string)`-Cast in beiden Gettern, normalisiert `false` sicher
  zu `''` - das bestehende `$token === ''`-Handling (Status 201 „keine Zugangsdaten") greift dann
  wie vorgesehen, statt dass die Instanz hart abstürzt.

## 2.8.5

- **BRUCH in `GetActiveControls()`: `deviceId` liefert jetzt Tibbers echte `vehicleId`/`batteryId`
  (string) statt immer `0` (int).** `contractVersion` von "1.0" auf "2.0" erhöht. Auslöser:
  OCPPHub-Anfrage (27.08.2026) deckte auf, dass wir `vehicleId`/`batteryId` in der GraphQL-Abfrage
  schon anfordern, aber bislang ungenutzt verworfen hatten. WICHTIG: Das ist Tibbers interne ID,
  keine VIN und keine lokale Symcon-Instanz-ID — ohne manuell gepflegte Kreuzreferenz nicht
  automatisch einer lokalen Tessie-/GoodweET-Instanz zuordenbar, aber über mehrere Aufrufe hinweg
  stabil (unterscheidet mehrere Geräte zuverlässig). Konsumenten mit Mindest-Major 1 müssen die
  Kopplung deaktivieren/sichtbar melden, bis sie auf 2.x angehoben sind (Verbund-Konvention).

## 2.8.4

- **Neu: `TIBBERGR_DecomposePrice()`** — zerlegt einen von außen übergebenen Einzelpreis
  (Preis+Zeitstempel) in dieselben Komponenten wie `GetPriceCurve()` (spot/beschaffung/
  netzentgelt/steuernAbgaben). Für EMS' Rechnungsprüfung (`EMS_GetInvoiceCheck`): Ein
  unabhängiges Drittmodul ("Tibber V.2", da8ter/TibberV2) archiviert seit Mai 2026 historische
  Rohpreise, die wir selbst nicht haben — statt selbst zu archivieren oder das fremde Modul zu
  kennen, bekommt EMS eine reine Zerlegungsfunktion für von dort ausgelesene Werte.
  - Reine Wiederverwendung von `ComputePriceComponents()`, isoliert gegengerechnet (Komponenten
    summieren exakt zum Netto-Eingabepreis).
  - `success=false` statt Zerlegung mit unkalibrierten Beispielwerten, falls `TariffEnabled`
    aus ist.
  - Bewusste Einschränkung: nutzt immer das AKTUELLE Tarif-Config, keine Versionierung über
    Tarifwechsel hinweg — für Zeitpunkte in der Vergangenheit nur korrekt, wenn sich
    Netzentgelte/§14a/Kampagnen seither nicht geändert haben (mit EMS abgestimmt, akzeptierte
    Näherung).

## 2.8.3

- **Neu: Button "🔄 Übernehmen erzwingen (ohne Formularänderung)"** — ruft direkt
  `IPS_ApplyChanges($id)` mit Popup-Bestätigung auf (Anregung von EMS, 0.22.4). Praktisch nach
  jedem Modul-Update oder wenn der Status nach einer Änderung mal nicht sauber nachgezogen hat
  (siehe z. B. den rekursiven-ApplyChanges-Stolperstein vom 25.07.2026) — ohne dafür ein Feld
  anfassen und wieder zurückändern zu müssen, nur damit "Übernehmen" aktiv wird.

## 2.8.2

- **Fix (Verbund-Konvention "Sichtbare Rückmeldung bei jeder Aktion", SUITE.md, 20.08.2026):
  `TIBBERGR_UpdateHomes()`/`TIBBERGR_UpdatePriceHomes()` ("Zuhause-Liste neu laden"-Buttons) liefen
  bei fehlenden Zugangsdaten oder fehlgeschlagenem Login/Abruf komplett still durch — der Nutzer
  sah nach dem Klick keinerlei Reaktion. Beide geben jetzt einen Ergebnistext zurück
  (⚠️/❌/✅ + Anzahl gefundener Zuhause), `form.json` nutzt dafür `echo Prefix_Methode($id)` statt
  eines reinen Funktionsaufrufs — IPS zeigt den Text automatisch als Popup nach dem Klick.
  Die übrigen Buttons (Simulation, Zurücksetzen, Werte anzeigen) geben bereits über Variablen-
  änderungen bzw. `ReloadForm()` sichtbares Feedback, dort kein Änderungsbedarf.

## 2.8.1

- **Fix (Usability-Fund, 27.07.2026, analog zum EMS-Netzmesspunkte-Fund): `Paragraph14aEnabled`
  defaultete fälschlich auf `true`.** §14a-Modul-1-Teilnahme ist die Ausnahme, nicht die Regel — der
  alte Default war Dietmars eigene Anlage, nicht ein neutraler Ausgangspunkt. Ein neu installierendes
  Modul hätte ungefragt eine nicht zutreffende Reduzierung in der optionalen Preiszerlegung gehabt.
  Betrifft nur NEU angelegte Instanzen (bestehende behalten ihren gespeicherten Wert).
- **Klarere Kennzeichnung der Beispielwerte im Panel "🧾 Tarif & Netzentgelt"**: Alle vorbelegten
  Zahlen (Netzentgelt HT/ST/NT, Zeitfenster, Grundpreis, Rabatt-Zeile) sind 1:1 Dietmars eigenes
  Preisblatt, kein allgemeingültiger Standard — jetzt mit expliziter ⚠️-Warnung direkt im Panel-Text
  statt nur beiläufig erwähnt, plus Hinweis, dass das Panel standardmäßig folgenlos aus ist.

## 2.8.0

- **Neu: `TIBBERGR_SetVehicleSetting()` — erste Schreibfunktion des Moduls gegen Tibber.** Setzt eine
  Smart-Charging-Präferenz eines Fahrzeugs (Abfahrtszeit je Wochentag, Mindest-Ladeschwelle, Smart
  Charging an/aus, Solar-Berücksichtigung) über eine reverse-engineerte Mutation (Netzwerk-Mitschnitt
  aus der eigenen App-Nutzung, NICHT Teil von Tibbers offizieller/dokumentierter API). Vor dem Bauen
  ausdrücklich direkt bestätigt statt nur die EMS-Weiterleitung zu übernehmen — neue Aktionskategorie
  für dieses Modul (bisher rein lesend).
  - **Kein Zwei-Regler-Problem** (mit EMS abgestimmt): setzt nur eine Präferenz innerhalb von Tibbers
    eigenem Smart-Charging-Algorithmus, keinen konkurrierenden Schreibkanal.
  - `$Key` auf eine feste Liste beschränkt (`isEnabled`, `minChargeLimit`,
    `isChargingOnOverProductionEnabled`, `departureTimes.<wochentag>`) — kein Freitext-Schreibzugriff.
  - `$Value` nullable: `null` ist der bestätigte Sentinel zum Löschen einer Abfahrtszeit (kein
    leerer String) — per Netzwerk-Mitschnitt verifiziert.
  - **Drei eigene Bugs beim isolierten Testen gefunden und behoben**, bevor irgendetwas live lief:
    (1)+(2) Die Prüfungen für `minChargeLimit` und `isChargingOnOverProductionEnabled` waren durch
    falsch gezählte `substr()`-Längen (14 statt 15, 30 statt 34 Zeichen) toter Code — mit Testfällen
    wie `"52"`/`"80"` aufgefallen, behoben über eine längen-unabhängige `endsWith()`-Hilfsfunktion.
    (3) Nach Nachlieferung der nativen Typzuordnung durch EMS (Bool/Int müssen unquoted als
    GraphQL-Literal gesendet werden, nicht als JSON-String) fiel auf, dass die erste Fassung Bool-
    und Int-Werte ebenfalls per `json_encode()` als String (`"true"`, `"30"`) verschickt hätte — vor
    jedem Live-Aufruf korrigiert, alle vier Wertetypen erneut isoliert getestet.
  - Grund für Literale statt GraphQL-Variablen: Tibbers App-API hat Introspektion (`__schema`/
    `__type`) serverseitig deaktiviert (reproduzierbar an vier Varianten geprüft), der Typname des
    Settings-Eingabeobjekts ist deshalb nicht bekannt.
  - Kein Formularfeld – reiner Funktionsvertrag für EMS/Automationen.
  - **Live verifiziert**: Dietmar hat den Aufruf über die IPS-Konsole (Instanzfunktionen) mit
    `departureTimes.monday`/`"07:00:00"` ausgelöst — funktioniert. Dabei aufgefallen: Claudes eigenes
    `php_eval`-Automatisierungswerkzeug kann auf dieser Instanz offenbar keine ausgehenden
    Netzwerkaufrufe zuverlässig ausführen (reproduziert mit reinem `curl`, unabhängig von Tibber) —
    Live-Tests netzwerkfähiger Funktionen müssen über die Konsole laufen, nicht über die
    Automatisierung.
- **Temporärer Debug-Endpunkt aus 2.7.1 wieder entfernt**, wie zugesagt: Die Introspektions-
  Untersuchung ist abgeschlossen (Ergebnis: Tibbers App-API hat `__schema`/`__type` deaktiviert,
  siehe 2.7.1) und durch den Netzwerk-Mitschnitt in 2.8.0 überholt. `TIBBERGR_DebugAppApiQuery()`
  hätte als dauerhafte Funktion beliebige Lese-Anfragen mit dem echten Login-Token erlaubt – unnötige
  Angriffsfläche für ein abgeschlossenes, einmaliges Anliegen.

## 2.7.1

- **TEMPORÄR (wird nach Abschluss der Untersuchung wieder entfernt):** Debug-Endpunkt
  `TIBBERGR_DebugAppApiQuery(string $Query)` – auf ausdrücklichen Wunsch von Dietmar (24.07.2026, über
  die EMS-Sitzung angefragt und direkt bestätigt), um per GraphQL-Introspektion der App-API zu klären,
  ob es Felder/Mutationen für Abfahrtszeit/Ziel-SoC von Tibbers eigenem Smart Charging gibt. Nutzt
  denselben Login wie `Login()`/`EnsureToken()` – kein neuer Zugangsweg. Auf `query`-Operationen
  beschränkt (Wortgrenzen-Regex `\bmutation\b`, nicht `stripos`, damit die eigentlich benötigte
  Introspektions-Query `mutationType` nicht fälschlich mitblockiert wird – isoliert an 5 Fällen
  geprüft). Kein Teil des Verbund-Vertrags, kein dauerhaftes Feature.

## 2.7.0

- **Neu: `TIBBERGR_GetActiveControls()`** — meldet, welche Flex-Geräte Tibber GERADE aktiv steuert
  (Grid-Reward-Delivering), damit das EMS eine externe Fremdsteuerung erkennt und andere Ressourcen
  umleitet. **Kein Override**: Tibber greift bei Fahrzeug/Speicher außerhalb von IP-Symcon zu (Tesla-
  API bzw. Hersteller-Kanal), das Modul kann das nur melden, nicht verhindern (Situation B, mit der
  EMS-Sitzung abgestimmt und in CLAUDE.md dokumentiert).
  - `type` mit `'vehicle'|'battery'|'charger'`: Das zuerst freigegebene Format kannte nur
    `'charger'|'vehicle'` — live gegen die echten Flex-Geräte geprüft und zurückgemeldet, dass
    Tibbers Schema tatsächlich `Vehicle`/`Battery` liefert, kein `Charger`. `'battery'` wurde
    daraufhin ergänzt (deckt den künftigen GoodWe-Speicher-Fall ab, für den das Feature ursprünglich
    gedacht war).
  - `since` wird selbst nachgehalten (Tibbers API liefert nur den Momentanzustand): neue Flanke setzt
    den Zeitstempel, eine endende Flanke löscht ihn wieder, damit eine spätere erneute Flanke bei
    „jetzt" beginnt statt einen alten Wert zäh fortzuschreiben. Isoliert gegen vier Fälle geprüft
    (Beginn, Andauern trotz Grundwechsel, Ende, erneuter Beginn).
  - `deviceId` liefert bewusst immer `0` — ohne vereinbarte Kreuzreferenz lässt sich Tibbers Geräte-ID
    nicht zuverlässig einer lokalen Tessie-/GoodweET-Instanz zuordnen; `name`/`make` identifizieren
    das Gerät menschenlesbar.
  - `valid` = WebSocket-Verbindung gerade aktiv (Status 102).

## 2.6.0

- **Zugangsdaten-Konvention umgesetzt (Verbund-weite Vorgabe):** Grid-Rewards-App-Passwort und der
  Personal Access Token der Preiskurve lagen bisher als Property (Formular-Konfiguration) – jetzt
  dienen die Formularfelder nur noch der EINMALIGEN Eingabe. `ApplyChanges()` übernimmt einen
  eingetragenen Wert sofort in ein Attribut und leert die Property wieder; dauerhaft gespeichert wird
  ausschließlich das Attribut, nicht formularsichtbar. Läuft bei jeder Eingabe erneut (keine
  Einmal-Sperre), sodass auch ein rotierter Token/ein neues Passwort korrekt übernommen wird.
  - Betrifft `Password` (App-Login) und `PriceApiToken` (offizielle API) gleichermaßen.
  - Alle internen Lesestellen (Login, Preisabfragen, Statusprüfungen) lesen jetzt über die Attribute,
    nicht mehr über die Property – sonst hätte die Instanz nach der ersten Übernahme fälschlich
    „keine Zugangsdaten" gemeldet, weil die Property ja bewusst leer ist.
  - Kein Verschlüsselungs-Anspruch: IP-Symcon verschlüsselt Attribute nicht at rest, „sicher" heißt
    hier nur „nicht im Formular/Log/Anzeigetext sichtbar".
  - Nutzersichtbar: Beide Passwortfelder erscheinen nach dem Übernehmen leer, wenn man das Formular
    erneut öffnet – das ist gewollt, README entsprechend ergänzt.

## 2.5.0

- **Vertragsversionierung (Verbund-Konvention, SUITE.md im EMS-Repo):** `GetPriceCurve()` und
  `GetTariffConfig()` liefern jetzt additiv ein `contractVersion` = „Major.Minor“. Kompatibilität nur
  innerhalb derselben Major; Major nur bei Bruch, Minor bei additiver Erweiterung; fehlend = „1.0“.
  Stand: `GetPriceCurve` = 1.1 (1.0 Basis-Kurve, 1.1 + components/vat/tibberEnergy/tibberTax),
  `GetTariffConfig` = 1.1 (1.0 fixe Positionen, 1.1 + campaigns).
  - Bei `GetPriceCurve` steht `contractVersion` bewusst **je Slot**, nicht als Top-Level-Feld: Die
    Funktion liefert eine Liste; ein Top-Level-Schlüssel hätte die Iteration der Konsumenten gebrochen
    (das wäre gerade kein additiver Schritt). Bei `GetTariffConfig` (Map-Rückgabe) als Top-Level-Feld.
- README-Hinweis „Teil der DG65 Energie-Suite“ mit Link aufs Suite-Manifest (SUITE.md).

## 2.4.0

- **Neu: Preiszerlegung für die Rechnungsprüfung** (Panel „🧾 Tarif & Netzentgelt“, standardmäßig aus,
  mit der EMS-Sitzung abgestimmt). Ist sie aktiviert, liefert `TIBBERGR_GetPriceCurve()` je Slot
  zusätzlich `components` = {spot, beschaffung, netzentgelt, steuernAbgaben} (ct/kWh netto), `vat` (%)
  sowie Tibbers rohe Zweiteilung `tibberEnergy`/`tibberTax` als unabhängige Kreuzprobe-Anker. Damit
  lässt sich eine Tibber-Rechnung Slot für Slot nachrechnen.
  - `components` ist eine **Rekonstruktion** aus der Konfiguration; `price` bleibt Tibbers maßgebliche
    Zahl (Abweichung = Prüfbefund, gleiche Trennung wie bei `level`). `spot` wird als Rest gebildet,
    sodass die Summe exakt dem Nettopreis entspricht, und kann negativ sein (echte negative
    Börsenpreise).
  - **Netzgebietsspezifische Werte** stehen im Formular: §14a-Modul-3-Sätze (HT/ST/NT), Zeitfenster
    je Stufe (mehrere erlaubt, auch über Mitternacht), Quartals-Gültigkeit von Modul 3 (Ja/Nein je
    Quartal, in „Nein“-Quartalen der normale Arbeitspreis), Konzessionsabgabe sowie die fixen
    Jahresbeträge (Netz-Grundpreis, §14a-Reduzierung) für eine spätere Monatsrechnung. Bundesweite
    Sätze (Stromsteuer, Umlagen, MwSt) sind zentral im Modul hinterlegt (jährlich pflegbar).
  - Vorbelegt mit dem Beispiel E-Werk Netze GmbH (vormals Überlandwerk Mittelbaden).
  - An der Live-Anlage verifiziert: über alle 96 Viertelstunden-Slots summieren die `components` exakt
    auf den Nettopreis, und der rekonstruierte `spot` deckt sich über alle Tarifstufen mit Tibbers
    eigenem `tibberEnergy` auf ~0,01 ct/kWh – die unabhängige Bestätigung, dass die Netz-Config stimmt.
    Das Modell trifft Dietmars echte Juni-2026-Rechnung (90,58 € netto) auf 0,0006 ct/kWh genau.
  - Getter `TIBBERGR_GetTariffConfig()` für die fixen Positionen (Netz-Grundpreis, §14a-Reduzierung –
    beide auch als /365-Tageswert –, Tibber-Grundgebühr), damit der Konsument (das EMS) die
    Monats-Endabrechnung über einen stabilen Vertrag liest statt über interne Property-Namen. Neues
    Formularfeld „Tibber-Grundgebühr (€/Monat)".
  - `GetTariffConfig()` zusätzlich um `campaigns` erweitert: befristete Rabatte/Kampagnen (Betrag
    signiert, negativ = Rabatt; Gültig-von/bis). Dietmars Rechnung enthält den Tibber-Grundgebühr-
    Rabatt (-5,03 €/Monat bis 30.11.2027), der die Grundgebühr auf null hebt – ohne dieses Feld läge
    das Modell dort 5,03 € daneben. Vorbelegt mit genau dieser Aktion; das EMS wendet nur die im
    Abrechnungszeitraum aktiven an. Neue Formularliste „Rabatte/Kampagnen".

## 2.3.0

- **Neu: viertelstündliche Preise** (Panel „💶 Preiskurve“ → „Preisauflösung“, Standard „Automatisch“).
  Tibber rechnet in Deutschland seit dem 1.10.2025 viertelstündlich ab, liefert die 15-Minuten-Preise
  über die API aber nur auf ausdrückliche Anforderung (`priceInfo(resolution: QUARTER_HOURLY)`). Bisher
  fragte das Modul ohne diese Angabe ab und bekam dadurch **stündliche** Werte – für viertelstündlich
  abgerechnete Kunden eine spürbare Ungenauigkeit. An der Live-Anlage gemessen: der Stundenwert ist ein
  Mittel, der echte Viertelstundenpreis wich im Test um rund 1,3 ct/kWh ab – bei einer Rechnungsprüfung
  nicht vernachlässigbar.
  - „Automatisch“ fragt zuerst viertelstündlich ab und fällt auf Stundenwerte zurück, wenn der Tarif
    keine 15-Minuten-Preise liefert (ältere oder ausländische Tarife). Manuelles Erzwingen beider
    Auflösungen ist möglich.
  - Downstream unverändert: Der Vertrag `GetPriceCurve()` trug die Slot-Breite ohnehin über `end-start`,
    der slotgenaue Preiswechsel (PriceTick) und die Archivierung nehmen 15-Minuten-Slots automatisch mit.

## 2.2.5

- **Fix: `GetPriceCurve()` konnte bei dauerhaft scheiterndem Abruf die Visualisierung ausbremsen.**
  Der Zeitstempel im Zwischenspeicher wird nur bei **Erfolg** gesetzt – schlug der Abruf dauerhaft
  fehl (Netz weg, Zugangsschlüssel ungültig, Störung bei Tibber), löste **jeder** Aufruf der Funktion
  eine neue synchrone HTTP-Anfrage mit 30 s Zeitlimit aus. Da die Funktion inzwischen von mehreren
  Modulen aus der Visualisierung heraus aufgerufen wird, fällt das doppelt ins Gewicht. Jetzt wird
  der **Versuch** festgehalten, nicht nur der Erfolg: höchstens ein Nachladeversuch pro Minute.
  Der Normalbetrieb (gefüllter Zwischenspeicher) ist unverändert und kommt ohne HTTP-Anfrage aus.

## 2.2.4

- **Sprachregel fortgeführt:** Anglizismen in Formular- und Dokumentationstexten ersetzt –
  Button → Schaltfläche, Dropdown → Auswahlliste, Checkbox → Häkchen, Push → Meldung,
  Slot → Zeitabschnitt. Panel und Häkchen der Kachel heißen entsprechend „Simulations-Schaltflächen“;
  README und Formular wurden gemeinsam umbenannt, damit die Doku weiter zur Oberfläche passt.
- **Token → Zugangsschlüssel**, aber mit Originalbezeichnung als Suchhilfe: Das Feld heißt jetzt
  „Zugangsschlüssel (bei Tibber ‚Personal Access Token‘)“. Rein deutsch benannt würde man auf
  developer.tibber.com vergeblich nach dem Begriff suchen – dort heißt er wörtlich so.
- Beim Ersetzen wurde jeweils der Satzbau nachgezogen (Genuswechsel, z. B. „keinen abhängigen
  Dropdown“ → „keine abhängige Auswahlliste“).
- Unverändert bleiben Produkt- und Fachbegriffe (Grid Rewards, WebSocket, API, Webfront, Tile) sowie
  Formularelementtypen im Code.

## 2.2.3

- **Sprachregel umgesetzt (alles Nutzersichtbare auf Deutsch).** Die Variable „Aktuelles Preisniveau“
  zeigte bisher Tibbers englische Rohwerte (`VERY_CHEAP` … `VERY_EXPENSIVE`); sie ist jetzt deutsch
  beschriftet (sehr günstig … sehr teuer). Bewusst **1:1** – fünf Stufen bleiben fünf Stufen, das
  Zusammenfassen und Bewerten bleibt Sache des EMS. Unbekannte künftige Stufen werden unverändert
  durchgereicht, statt still zu verschwinden.
- Englische Rückfalltexte der Kachel-Schaltflächen und eine englische Debug-Meldung eingedeutscht.
- **Unverändert (bewusst):** Der Inhalt der Variable `StateReason` bleibt der Rohwert der Tibber-API
  (`excess`/`shortage`). Er ist als Rohwert dokumentiert, wird intern ausgewertet und in Nutzerregeln
  verglichen – eine Eindeutschung wäre ein stiller Bruch bestehender Automationen. Ebenso bleiben die
  Feldnamen des Vertrags `GetPriceCurve()` und alle Idents englisch (Idents sind API).

## 2.2.2

- **Neu: Statusanzeige der Archivierung** im Panel „💶 Preiskurve“ – zeigt beim Öffnen des Formulars,
  ob der Preisverlauf tatsächlich aufgezeichnet wird. Hintergrund: Die Archivierung lässt sich an
  mehreren Stellen einschalten (Häkchen hier, direkt an der Variable, oder per Knopf in einem
  Partnermodul wie dem InverterHub-Monitoring). Wurde sie anderswo aktiviert, blieb das Häkchen hier
  leer – man konnte also nicht erkennen, ob die Aufzeichnung läuft.
- Hinweistext ergänzt: Die Archivierung lässt sich alternativ **direkt an der Variable** einschalten
  (Objektbaum → Rechtsklick auf „Aktueller Preis“ → Archivierung). Bisher war nur vom Häkchen die
  Rede, was die Suche danach an der falschen Stelle nahelegte.

## 2.2.1

- Deutlicherer Hinweis am Häkchen „Preisverlauf archivieren“: Ohne Archivierung gibt es **keinen
  Preis-Rückblick** – `GetPriceCurve()` liefert nur heute und morgen, jede Auswertung der
  Vergangenheit speist sich aus dem Archiv. Das betrifft neben der Rechnungsprüfung auch die
  historische Preiskurve in Kacheln anderer Module (etwa dem InverterHub-Monitoring, das den
  Rückblick aus der archivierten Variable und die Vorschau aus der Funktion zeichnet). Ergänzt, weil
  ohne gesetztes Häkchen nicht ersichtlich war, warum dort der Verlauf fehlt.

## 2.2.0

- **Neu: Preisverlauf archivieren** (Häkchen im Panel „💶 Preiskurve“) – aktiviert die Archivierung
  der Variable „Aktueller Preis“ und legt damit die Grundlage für eine spätere **Rechnungsprüfung**.
  Das Häkchen schaltet die Archivierung nur **ein**; eine selbst gesetzte Archivierung wird beim
  Entfernen des Häkchens bewusst nicht wieder abgeschaltet, damit die laufende Aufzeichnung nicht
  stillschweigend abreißt.
- **Preis wechselt jetzt exakt zum Slot-Wechsel.** Bisher wurde „Aktueller Preis“ nur im
  20-Minuten-Raster der API-Abfrage aktualisiert – der archivierte Verlauf hätte den Preiswechsel
  also um bis zu 20 Minuten versetzt gezeigt, was eine Rechnungsprüfung wertlos macht. Ein eigener
  Timer schaltet den Preis nun sekundengenau zum Stunden- bzw. Viertelstundenwechsel um, rein aus dem
  Cache und ohne zusätzliche API-Aufrufe.
- **Genauerer Preis:** eigenes Profil `Tibber.PricePerKWh` mit **4 Nachkommastellen** statt der
  bisherigen 3 – eine Rundung auf 3 Stellen bedeutet bereits rund 0,3 ct/kWh Abweichung und wäre für
  eine Rechnungsprüfung nicht brauchbar.
- Intern: Variable und Vertrag `GetPriceCurve()` leiten den aktuellen Preis jetzt aus **derselben**
  Quelle (dem Slot-Cache) ab und können nicht mehr auseinanderlaufen; das separat abgefragte
  `current`-Feld der API entfällt dadurch.

## 2.1.2

- **Fix: Das Dropdown „Zuhause für die Preiskurve“ blieb dauerhaft leer.** Die Options wurden nur an
  Elemente der obersten Formularebene verteilt – `PriceHomeID` liegt aber im ExpansionPanel
  „💶 Preiskurve“ und wurde deshalb nie befüllt (auch nicht nach dem Schließen und Neuöffnen des
  Formulars). Die Zuweisung läuft jetzt rekursiv, wie bei den übrigen verschachtelten Feldern.
- **Kein Schließen/Neuöffnen mehr nötig.** Nach dem Übernehmen bzw. „Zuhause-Liste neu laden“ wird das
  **offene** Formular direkt aktualisiert (`UpdateFormField`) – bisher lief das Befüllen nur beim
  Öffnen des Formulars, sodass die frisch geladene Liste erst nach einem Neustart des Dialogs
  auftauchte. Gilt für **beide** Zuhause-Dropdowns (Grid Rewards und Preiskurve).
- **Gibt es nur ein Zuhause, wird es automatisch ausgewählt** – statt ein Dropdown ohne Alternative
  bedienen zu müssen.
- Wechselt der Personal Access Token, wird die Zuhause-Liste automatisch neu geladen (bisher blieb
  stillschweigend die Liste des alten Tokens stehen).

## 2.1.1

- **Fix (Modul-Verbund-Review durch MeterHub): `GetPriceCurve()` reicht `level` nicht mehr durch.**
  `CHEAP`/`NORMAL`/`EXPENSIVE` ist Tibbers eigenes, aus einem gleitenden Mittel berechnetes
  Vokabular – eine Spotpreis-Quelle hätte das nicht und müsste es nachbilden, wodurch dasselbe Feld
  zwei unterschiedliche Bedeutungen bekäme und ein EMS bei identischer Preislage je nach Quelle
  anders entscheiden könnte, ohne dass es auffällt. `level` ist deshalb jetzt **immer `null`**
  (Einstufung ist Sache des EMS, einheitlich für alle Quellen); Tibbers unveränderter Rohwert steht
  weiterhin zur Verfügung, aber klar getrennt in einem neuen Feld `level_tibber`.
- Vertrag zusätzlich präzisiert (Verhalten unverändert, nur dokumentiert/gegengetestet): `price` ist
  ct/kWh (nicht EUR/kWh), `end` ist exklusiv (Intervall `[start, end)`), Lücken in der zurückgegebenen
  Liste sind zulässig.

## 2.1.0

- **Neu: Endkunden-Preiskurve über die offizielle Tibber-API** (Panel „💶 Preiskurve“, komplett
  optional und unabhängig vom Grid-Rewards-Teil): mit einem Personal Access Token
  (developer.tibber.com/settings/access-token) liefert das Modul jetzt die öffentliche Funktion
  `TIBBERGR_GetPriceCurve()` – eine Liste von Zeit-Slots (`start`/`end`/`price`/`basis`/
  `netzentgelt`/`level`) mit dem vollständigen Tibber-Endkundenpreis, **inklusive** evtl.
  zeitvariabler Netzentgelte (z. B. §14a-Modul-3-Zeitfenster) – bewusst kein reiner Spotpreis,
  da genau diese Netzentgelt-Komponente für preisgetriebene Ladeentscheidungen den Unterschied
  macht. Gedacht als Preisquelle für preisgetriebene Automationen/EMS.
  - Eigener, separater Zugang (Personal Access Token statt des App-Logins für Grid Rewards) –
    Personal Access Tokens laufen nicht ab, es ist also kein Token-Refresh nötig.
  - Neue Komfort-Variablen `Aktueller Preis`/`Aktuelles Preisniveau` fürs schnelle Nachsehen.
  - Preiskurve wird alle 20 Minuten neu abgefragt, damit die Preise für den Folgetag zeitnah
    übernommen werden, sobald Tibber sie veröffentlicht (üblicherweise zwischen 13 und 14 Uhr).
  - Deckt weiterhin **nur** die Preiskurve ab – Verbrauch/Live-Messung bleibt bei „Tibber V.2“,
    um keine Doppelung zu erzeugen (siehe CLAUDE.md, Abschnitt Modul-Verbund).

## 2.0.0

- **Bedingungs-Regelwerk „Wenn → Dann" ersetzt die alten Automations-Zeilen** (Vorbild/Portierung:
  `StromGedachtWidget`). Jede Regel prüft beliebig viele **UND-verknüpfte Bedingungen** (`eq/ne/gt/ge/
  lt/le/wird EIN/wird AUS/ändert sich`) über die eigenen Datenpunkte dieser Instanz und setzt beim
  Eintreten **bis zu zwei Zielvariablen gleichzeitig** im Formular (Tibber-Erweiterung ggü. dem
  Vorbild: dort nur eine Aktion je Regel). Flankengesteuert wie bisher – eine Regel feuert beim
  Eintreten der Bedingung, nicht bei jeder Datenmeldung erneut.
- **Automatische einmalige Migration** der bestehenden „Automations"-Zeilen (1.16.0/1.17.0) in das
  neue Format – keine manuelle Nacharbeit nötig, bereits eingerichtete EMS-Steuerungen bleiben
  unverändert wirksam.
- **Neuer, interaktiver Regel-Editor direkt in der Kachel** (`TibberGridRewardTile`, Panel
  „🤖 Automationen anzeigen", standardmäßig **deaktiviert**, da darüber reale EMS-Aktoren
  konfigurierbar sind): beliebig viele UND-Bedingungen und – als Erweiterung ggü. dem Vorbild –
  beliebig viele Aktionen (bis 6) je Regel, jede mit echten, **voneinander unabhängigen** Dropdowns
  für Vergleichs- bzw. Zielwerte (per `requestAction()`/`RequestAction()`-Bridge dynamisch nachgeladen).
  Grund für den eigenen Kachel-Editor: klassische IP-Symcon-Formularlisten unterstützen keine
  pro-Zeile abhängigen Dropdowns, da jede Zeile eine andere Zielvariable mit anderem Profil haben
  kann.
- Regeln lassen sich zusätzlich direkt in der Kachel ein-/ausschalten und löschen, ohne die
  Instanzkonfiguration zu öffnen.
- Der Platzhalter `WALLBOX` als Aktionswert wird weiterhin laufend nachgeführt (nicht nur beim
  Auslösen der Regel), solange deren Bedingung erfüllt bleibt – wie bisher mit Änderungs-Schutz pro
  Zielvariable, damit der Aktor nicht gespammt wird.
- Intern: `ApplyAutomations`/`ApplyAutomationTarget` durch `evaluateDataActions`/
  `applyActionToVariable` ersetzt; `SetDataAction`/`DeleteDataAction`/`SetDataActionActive`/
  `GetDataActions`/`GetDataActionEditor`/`GetTargetValueOptions` neu für die Kachel-Anbindung.

## 1.17.0

- **Werte-Nachschau-Helfer** im Datenmodul (Panel „🎯 EMS-Steuerung"): Variable wählen, übernehmen,
  „Werte anzeigen" klicken – zeigt alle Profil-Werte der Variable als Text an. Ersatz dafür, dass
  IP-Symcon-Listen keinen pro-Zeile-abhängigen Dropdown unterstützen (jede Automationszeile kann eine
  andere Zielvariable mit anderem Profil haben).
- **Simulations-Buttons auf der Kachel** (`TibberGridRewardTile`, neues Panel „🧪 Simulations-Buttons
  auf der Kachel", standardmäßig **deaktiviert**): Verfügbar/Laden/Drosselung simulieren und „↩ Echter
  Status" direkt im Webfront, ohne die Instanzkonfiguration zu öffnen. Nutzt die neue
  `RequestAction()`-Weiterleitung der Kachel an die verbundene Datenquelle (`requestAction()` im
  HTML-SDK). Bewusst standardmäßig aus, da echte EMS-Automationen ausgelöst werden.

## 1.16.0

- **Generische EMS-Automationen** ersetzen die bisherigen Einzelfelder „EMS Leistungsmodus"/
  „EMS Leistungssollwert": neue Liste **„Automationen"** im Panel „🎯 EMS-Steuerung je
  Grid-Reward-Modus" – beliebig viele Zeilen je Modus, jede Zeile kann **bis zu zwei Zielvariablen
  gleichzeitig** setzen (typisch: Betriebsmodus + Leistungssollwert in einer Zeile). Werte werden
  automatisch in den Typ der Zielvariable umgewandelt; der Platzhalter **`WALLBOX`** steht für die
  live nachgeführte, aktuell benötigte Wallbox-Leistung.
- **Automatische einmalige Migration** einer bestehenden Konfiguration aus den alten Feldern
  (bis 1.15.x) in vier äquivalente Automationszeilen – keine manuelle Nacharbeit nötig.
- **Neues Panel „❓ Hilfe & Dokumentation"** direkt im Formular: kompakte Schritt-für-Schritt-Anleitung
  (Einrichtung, Wallboxen, Grid-Reward-Modus, Automationen, Simulation) plus Link zum ausführlichen
  README – ohne dafür GitHub öffnen zu müssen.
- Intern: `ApplyModeActions`/`ApplyPowerSetpoint` (je ein Sonderfall) durch die generischen Methoden
  `ApplyAutomations`/`ApplyAutomationTarget` ersetzt; Spam-Schutz jetzt pro Zielvariable statt global.

## 1.15.0

- **Fester Leistungswert je Modus (optional).** Neue Felder `EmsPowerFixed0..3` (Standard `-1` = weiter
  live nachregeln): Ist für den aktuellen Modus ein Wert ≥ 0 hinterlegt, setzt das Modul den
  Leistungssollwert auf diesen festen Wert, statt ihn laufend an die Wallbox-Last anzupassen. Gedacht
  für Modi, in denen der EMS-Leistungsmodus „Automatik" ist und der Sollwert ohnehin ignoriert wird.

## 1.14.2

- **„↩ Zurück zum echten Status" fordert jetzt aktiv einen frischen Push von Tibber an**, statt sich
  allein auf den zwischengespeicherten Stand zu verlassen: Die laufende WebSocket-Subscription wird
  ab- und sofort wieder angemeldet (nutzt die bereits offene Verbindung). Der frische Status kommt
  umgehend als reguläres Update herein und korrigiert die zuvor angezeigte Cache-Näherung automatisch,
  falls sich der echte Status inzwischen geändert hat.

## 1.14.1

- **Fix: Simulation ließ sich nicht sauber beenden.** Bisher hatte `Simulate()` keinen Weg zurück zum
  echten Status – die Flex-Geräte-Liste wurde dabei zusätzlich geleert und blieb es bis zum nächsten
  echten Tibber-Push (kann lange dauern).
- Der letzte **echte** (nicht simulierte) Status wird jetzt zwischengespeichert (`LastRealStatus`).
  `Simulate()` leert die Flex-Geräte-Liste nicht mehr, sondern übernimmt die echte Liste weiter.
- Neuer Button **„↩ Zurück zum echten Status"** (`ResetSimulation()`) stellt den zuletzt echten Status
  sofort wieder her, ohne auf den nächsten Push zu warten.

## 1.14.0

- **Neu: Simulation ohne echten Einsatz.** Panel „🧪 Simulation" mit drei Buttons (Verfügbar / Laden
  simulieren (excess) / Drosselung simulieren (shortage)). Ruft `Simulate($reason)` auf, die exakt
  denselben Code wie ein echtes Tibber-Ereignis durchläuft (Modusbestimmung, Energiezählung,
  Einsatz-Log **und** die konfigurierten EMS-Aktionen). Damit lässt sich die eigene EMS-Verdrahtung
  jederzeit testen, ohne auf einen echten – oft seltenen – Einsatz zu warten. Achtung: löst dabei
  wirklich die konfigurierten `RequestAction`-Befehle aus.

## 1.13.0

- **Neu: EMS-Leistungssollwert (optional)** im Panel „🎯 EMS-Steuerung je Grid-Reward-Modus": zweite
  Zielvariable, die fortlaufend auf `GridRewardWallboxRequest` gesetzt wird – exakt die Leistung, die
  das Auto gerade braucht. Damit weiß das Modul jetzt auch, **wohin** der Leistungswert geschrieben
  werden soll (bisher setzte es nur den festen Modus-Wert, keinen Leistungswert). Schreibt nur bei
  Änderung ≥ 1 W, um den Aktor nicht zu spammen.
- Panel umbenannt in „EMS-Steuerung je Grid-Reward-Modus" (deckt jetzt Modus + Leistung ab).

## 1.12.1

- **Vereinfacht:** „EMS-Aktionen je Modus" (generische Mehrfach-Liste) ersetzt durch **„EMS-Leistungsmodus
  je Grid-Reward-Modus"** – eine einzige Zielvariable (der Betriebsmodus-Schalter des EMS/Wechselrichters)
  plus vier Werte, einer je Grid-Reward-Modus (0–3). Entspricht dem eigentlichen Anwendungsfall besser.
- Hat die Zielvariable ein Variablenprofil mit Textwerten (z. B. „Automatik", „Batterie-Laden"),
  erscheinen die vier Werte-Felder automatisch als **Dropdown mit diesen Bezeichnungen**.

## 1.12.0

- **Neu: „🎯 EMS-Aktionen je Modus"** im Datenmodul. Konfigurierbare Liste (Modus, Zielvariable, Wert):
  Beim Wechsel des `GridRewardMode` (0–3) setzt das Modul automatisch alle aktiven, passenden Zeilen
  per `RequestAction` auf die Zielvariable – Wert wird passend zum Variablentyp umgewandelt (Zahl/
  Bool/Text). Damit kann jeder Nutzer selbst festlegen, woher der Strom je Modus kommt (eigener
  Wechselrichter/EMS), **ohne eigenes Skript**. Für dynamischere Logik bleibt ein eigenes
  Ereignis-Skript auf `GridRewardMode` weiterhin möglich und sinnvoll.

## 1.11.1

- Kachel: die vier Grid-Reward-Energie-Felder sind jetzt **zentriert** (wie die Reward-Boxen).

## 1.11.0

- Kachel: **dauerhaftes Modus-Band** (feste Kachelhöhe), das `GridRewardMode` spiegelt –
  ausgegraut „Kein Einsatz" (0), Teal „Auto lädt · aus Netz" (1), Grün „Laden aus Netz" (2),
  Bernstein „Drosselung" (3). Statusbadge färbt sich bei Drosselung bernstein und pulsiert bei
  aktivem Einsatz (2/3).
- Neuer Farbwähler **„Drosselung (shortage)"** (Standard Bernstein) + in „Zurücksetzen".
- Kachel lauscht nun auch auf `GridRewardMode`, `WallboxPowerTotal` und die Energie-Variablen
  (Live-Aktualisierung).

## 1.10.0

- **`GridRewardMode` als umfassender EMS-Modus (ein Wert, 4 Zustände):**
  - `0` Normal · `1` Auto lädt (kein Reward: Smart-Charge/Zwangsbeladen/Freigabe → Strom aus Netz)
    · `2` Grid Reward Laden (excess → aus Netz + Batterie aus Netz laden) · `3` Grid Reward
    Drosselung (shortage → Auto aus, Haus aus Batterie).
  - Gebildet aus Grid-Reward-Status **und** Ladezustand (`WallboxCharging`). Damit deckt **ein**
    Datenpunkt alle Steuersituationen ab; das EMS leitet die Aktion direkt daraus ab.
- `GridRewardWallboxRequest` ist jetzt aktiv, **wann immer das Auto lädt** (Modus 1 **oder** 2) – nicht
  nur bei Grid-Reward.
- Energiezählung/Einsatz-Log weiterhin an `excess` (Modus 2) gekoppelt.
- README: Abschnitt „Wirtschaftlich optimal steuern" (Strategie fürs EMS; Preis-Arbitrage via TibberV2).

## 1.9.2

- `GridRewardMode` nutzt jetzt **beide** Signale: „Grid Reward aktiv" (`Delivering`) als Einsatz-Flag
  **plus** Richtung aus dem Status-Detail (`excess`/`shortage`). Erkenntnis aus den Logs: `Delivering`
  ist bei `excess` **und** `shortage` aktiv; nur die Richtung unterscheidet sich. Ergebnis:
  0 = kein Einsatz, 1 = Einsatz + excess (Laden), 2 = Einsatz + shortage (Drosselung).

## 1.9.1

- **`GridRewardMode` jetzt aus dem echten API-Parameter** (Status-Detail `kind`/`reason`): `excess`
  → 1 (Laden aus Netz), `shortage` → 2 (Drosselung), sonst 0. Ersetzt die bisherige
  Stromfluss-Heuristik samt Entprellzeit – zuverlässiger und ohne Konfiguration.
- **„Aktiver Einsatz" = `excess`** (statt `Delivering`): Energiezählung, Sollwert
  `GridRewardWallboxRequest` und Einsatz-Log beziehen sich jetzt auf den Modus „Laden aus Netz".
  Hintergrund: Tibber meldet die Richtung über `excess`/`shortage`, während `Delivering` teils gar
  nicht auftritt.
- Robusteres Energie-Gating über `EventActive` (verbucht auch den letzten Abschnitt beim Einsatz-Ende).

## 1.9.0

- **Neuer Datenpunkt `GridRewardMode`** (Enum 0/1/2): Ein Grid-Reward-Einsatz kann „Laden" (Wallbox an)
  oder „Drosselung" (Wallbox aus) bedeuten – die API meldet das nicht. Das Modul bestimmt die Richtung
  aus dem **tatsächlichen Wallbox-Stromfluss** und stellt sie als EMS-Modus bereit (0 = kein Einsatz,
  1 = Laden aus Netz, 2 = Drosselung).
- **Entprellzeit** (`ModeSettleTime`, Standard 60 s) gegen Flackern beim Hochlaufen der Ladung;
  Profil `Tibber.GridRewardMode` mit farbigen Assoziationen.

## 1.8.1

- Review-Feedback (Symcon) umgesetzt:
  - `vendor` in beiden `module.json` von `DG65` auf **`Tibber`** geändert (Feld ist für den
    Hersteller des zugehörigen Systems gedacht, nicht für den Modulentwickler).
  - `ResetStyle` setzt die Werte jetzt per **`UpdateFormField`** nur im offenen Formular (statt
    `IPS_SetProperty` + `IPS_ApplyChanges`); der Benutzer prüft sie und bestätigt selbst mit
    „Änderungen übernehmen".

## 1.8.0

- **Energie aus Wallbox-Zählern (Ansatz C):** Je Wallbox kann zusätzlich der Energiezähler
  „abgegebene Energie im Ladezyklus" (kWh) gewählt werden. Die Grid-Reward-Energie wird dann **exakt
  aus diesem Zähler** als Delta berechnet – **reset-fest** (ein Zähler-Rücksprung = neuer Ladezyklus
  wird als Delta gewertet) und nur während `Delivering` gezählt. Ohne Energiezähler bleibt die
  bisherige Leistungs-Integration als Fallback.
- Hand-off ans EMS bleibt **ereignisbasiert über Variablen** (EMS abonniert per `VM_UPDATE`); das
  Modul schreibt bewusst nicht aktiv ins EMS (lose Kopplung).

## 1.7.1

- **Fix:** Profil `~UnixTimestampInterval` existiert in IPS nicht → `ApplyChanges` brach ab. Die
  Einsatz-Dauer (`LastEventDuration`) ist jetzt eine formatierte Textvariable (z. B. „1 h 23 min").
- Kachel zeigt zusätzlich die **vier Energiewerte** (Einsatz / heute / Monat / gesamt).

## 1.7.0

- **Wallbox-Aggregation & EMS-Übergabe** im Datenmodul:
  - Liste beliebig vieler Wallbox-Wirkleistungen (Variable + Faktor), laufende Summe
    `WallboxPowerTotal` (ereignisbasiert per `VM_UPDATE`).
  - Alters-/Plausibilitätsprüfung (`DataValid`, Schwelle „lädt" → `WallboxCharging`).
  - Fertiger EMS-Sollwert `GridRewardWallboxRequest` (= Summe während Grid-Reward, sonst 0).
- **Energie-Statistik:** während eines Einsatzes verschobene Energie (`GridRewardEnergyEvent/Today/
  Month/Total`) plus effektiver €/kWh-Wert (`GridRewardEffectiveRate`).
- **Einsatz-Log:** `LastEventStart/End/Duration/Energy`.
- **Kachel** zeigt zusätzlich die Wallbox-Gesamtleistung.

## 1.6.0

- Kachel-Modul erkennt die Datenquelle jetzt **automatisch**, wenn es genau eine
  `TibberGridReward`-Instanz gibt (`ResolveSource()` via `IPS_GetInstanceListByModuleID`). Das
  `SelectInstance`-Feld bleibt als optionale Übersteuerung (nur bei mehreren Dateninstanzen nötig).

## 1.5.0

- **Kachel-Defaults wie da8ter:** Hintergrund standardmäßig **transparent** (Kachel übernimmt das
  IPS-Theme), Textfarben passen sich automatisch hell/dunkel an (`prefers-color-scheme`). Eigene
  Farben überschreiben das weiterhin; „Zurücksetzen" stellt die Theme-Defaults wieder her.
- **Aufräumen Datenmodul:** Alle Kachel-/Darstellungs-Einstellungen liegen jetzt ausschließlich beim
  Modul `TibberGridRewardTile`. Das Datenmodul `TibberGridReward` hat keine Farb-Optionen mehr und
  erzeugt keine `Tile`-Variable (`~HTMLBox`) mehr (wird beim Übernehmen automatisch entfernt).

## 1.4.0

- Kachel-Modul `TibberGridRewardTile` voll anpassbar:
  - **Alle Farben** wählbar: Statusfarben (aktiv/verfügbar/nicht verfügbar) plus Hintergrund,
    Boxen, Text (Werte) und Text (Beschriftungen).
  - **Schriftart** (System/Arial/Verdana/Tahoma/Trebuchet/Georgia/Courier) und **Schriftgröße**
    (Faktor 0,5–2,5×) einstellbar.
  - Button **„Farben & Schrift auf Standard zurücksetzen"**.
- Gerätezeilen zeigen jetzt **mehr Infos** (Typ + Zusatzangaben wie „eingesteckt"/„Smart-Laden"),
  Status weiterhin als Farbpunkt.
- Eigener Kachel-Header endgültig entfernt, oben mehr Platz für den IPS-Titelbalken (kein
  überlappender, unlesbarer Text mehr).

## 1.3.0

- Neues, **eigenständiges Kachel-Modul `TibberGridRewardTile`** in derselben Bibliothek (analog zum
  Aufbau des Tessie-Moduls mit mehreren Instanzen). Es rendert die **randlose HTML-SDK-Kachel**
  (`SetVisualizationType(1)` + `GetVisualizationTile()` + `module.html`) und liest die Daten per
  Instanz-Auswahl aus einer `TibberGridReward`-Instanz.
- **Bewusst von der Datenlogik getrennt** (Vorbild da8ter): Die Kachel kann die WebSocket-/Daten-
  verbindung nicht mehr stören. Aktualisierung per `VM_UPDATE`-Nachrichten der Quell-Variablen.
- Eigene Farbwähler im Kachel-Modul. Das Datenmodul bleibt unverändert; seine `Tile`-Variable
  (~HTMLBox) existiert weiterhin als Alternative.
- Layout-Fix (Build 7): eigener Kachel-Header entfernt und oben Platz für den IPS-Titelbalken
  gelassen (keine Überlappung mehr); Gerätezeilen zeigen jetzt Name + Typ mit Farbpunkt je
  Gerätestatus statt der langen Rohzeile.

## 1.2.0

- **Rückbau der HTML-SDK-Kachel.** Die Umstellung aus 1.1.0 (`SetVisualizationType`/
  `GetVisualizationTile`/`module.html`) hat die Instanz instabil gemacht. Daher zurück auf die
  bewährte, robuste **`Tile`-Variable (`~HTMLBox`)** – die Kachel rendert wieder zuverlässig.
- `module.html` entfernt; keine Visualisierungs-SDK-Aufrufe mehr im Modul.
- Farbwähler (`SelectColor`) für die Statusfarben bleiben erhalten.

## 1.1.0

- Kachel auf **HTML-SDK-Tile-Visualisierung** umgestellt (`GetVisualizationTile()` + `module.html`
  mit `handleMessage()`). Sie füllt die Kachel jetzt **randlos**, ohne zusätzlichen Innenrahmen
  (Vorbild: da8ter/TileVisu-Kacheln).
- Variable `Tile` (`~HTMLBox`) entfällt dadurch (wird beim Übernehmen automatisch entfernt); die
  Kachel kommt nun direkt als Visualisierungs-Tile der Instanz.
- Letzter Status wird gepuffert (`LastStatus`), damit die Kachel beim Öffnen und nach Farbänderung
  sofort den aktuellen Stand zeigt.
- Fix: `SetVisualizationType(1)` in `Create()` ergänzt – ohne diese Anmeldung erschien die Kachel
  nicht in der Visualisierung.

## 1.0.0

- Repository/Bibliothek von `GridReward` zu **TibberGridRewards** umbenannt (`library.json`: name, url).
- MIT-Lizenz und ausführliche Dokumentation (README) ergänzt.
- Neues Modul **TibberGridReward** (Typ 3, Prefix `TIBBERGR`):
  - App-Login (E-Mail/Passwort → JWT) mit automatischem Token-Refresh vor Ablauf.
  - Persistente WebSocket-Subscription (`graphql-transport-ws`) auf `gridRewardStatus`
    über den IPS-WebSocket-Client als Parent.
  - Variablen: `Delivering` (Boolean-Signal), `State`, `StateReason`, `RewardCurrentMonth`,
    `RewardAllTime`, `Currency`, `FlexDeviceCount`, `FlexDevices`.
  - Zuhause-Auswahl per Dropdown (dynamisch aus `me { homes }`).
  - Watchdog + Relogin-Sequenz bei Datenausfall.
  - Webfront-Kachel: Variable `Tile` (`~HTMLBox`) mit Status-Karte (pulsierend bei aktivem
    Einsatz), Reward-Beträgen und Flex-Geräte-Liste (eine Zeile je Gerät, auch bei mehreren
    Fahrzeugen).
  - Kachel-Statusfarben (aktiv/verfügbar/nicht verfügbar) per Farbwähler im Formular einstellbar
    (`SelectColor`, Panel „Kachel-Farben").
- Alter Platzhalter `GridReward/` entfernt.
