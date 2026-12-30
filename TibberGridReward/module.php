<?php

declare(strict_types=1);

// Anbindungen weiterer Stromanbieter (seit 2.15.0): reine Klassen ohne Symcon-Abhängigkeit, im Ordner libs
require_once __DIR__ . '/../libs/OctopusDE.php';
require_once __DIR__ . '/../libs/OstromDE.php';
require_once __DIR__ . '/../libs/SetupAssistant.php';
require_once __DIR__ . '/../libs/BatteryProbe.php';
require_once __DIR__ . '/../libs/BatteryControl.php';

/**
 * TibberGridReward
 *
 * Abonniert den Tibber-Grid-Rewards-Status über die (inoffizielle) Tibber-App-API und stellt
 * ihn als IP-Symcon-Variablen bereit. Kernzweck: die Boolean-Variable "Delivering" als Trigger,
 * um bei einem aktiven Grid-Reward-Einsatz eigene Geräte zu steuern (z. B. GoodWe-Speicher auf
 * Entladesperre, Wallbox-Last aus dem Netz).
 *
 * Zusätzlich (seit 2.1.0, eigenständig von Active/Email/Password): liefert über die OFFIZIELLE
 * Tibber-API (Personal Access Token) die Endkunden-Preiskurve (GetPriceCurve()) für preisgetriebene
 * Automationen/EMS – als Endkundenpreis inkl. evtl. zeitvariabler Netzentgelte (z. B. §14a Modul 3),
 * NICHT nur ein reiner Spotpreis. Verbrauch/Live-Messung/Pulse deckt weiterhin das Modul "Tibber V.2"
 * (da8ter/TibberV2) ab – bewusst keine Doppelung dort.
 *
 * WS-Anbindung über den IPS-WebSocket-Client als Parent (Muster analog Tibber_Realtime aus TibberV2).
 */
class TibberGridReward extends IPSModule
{
    use TibberSetupAssistant; // Einrichtungsassistent und Anmeldefenster (seit 2.16.0)
    use TibberBatteryProbe;   // lesende Prüfung der Speicherdaten bei Tibber (seit 2.17.0)
    use TibberBatteryControl; // Smart-Modus des Speichers schalten (seit 2.17.0)

    // IPS-WebSocket-Client (I/O), wird als Parent benötigt
    private const WS_CLIENT_MODULE = '{D68FD31F-0E90-7019-F16C-1949BD3079EF}';
    // DataID für SendDataToParent an den WebSocket-Client
    private const WS_DATA_ID = '{79827379-F36E-4ADA-8A95-5F8D1DC92FA9}';

    // Tibber-App-API (inoffiziell – einziger Weg zu Grid Rewards)
    private const AUTH_URL = 'https://app.tibber.com/v1/login.credentials';
    private const GQL_URL  = 'https://app.tibber.com/v4/gql';
    private const WS_URL   = 'wss://app.tibber.com/v4/gql/ws';

    // Offizielle Tibber-API (Personal Access Token, developer.tibber.com) – nur für die Preiskurve
    private const PRICE_GQL_URL = 'https://api.tibber.com/v1-beta/gql';

    // IPS Archive Control – für die optionale Archivierung des Preisverlaufs
    private const ARCHIVE_MODULE = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';

    // Mindestabstand zwischen zwei gescheiterten Nachlade-Versuchen in GetPriceCurve()
    private const PRICE_RETRY_SECONDS = 60;

    /** Grund des letzten fehlgeschlagenen HttpPost() ('' = keiner), nur für die laufende Anfrage. */
    protected $lastHttpError = '';

    // Verbindung: erster Wartewert und Obergrenze beim Neuverbinden im Fehlerstatus (SUITE.md Nr. 27),
    // Wächter nach dem Verbindungsaufbau bzw. nach einem Neuverbinden, solange noch keine Nachricht kam.
    private const RECONNECT_FIRST_SECONDS = 5;
    private const RECONNECT_MAX_SECONDS = 300;
    private const WATCHDOG_CONNECT_MS = 300000;

    // Vertragsversionen "Major.Minor" (Verbund-Konvention, SUITE.md im EMS-Repo). Kompatibilität nur
    // innerhalb derselben Major; Major NUR bei Bruch, Minor bei additiver Erweiterung.
    private const CONTRACT_PRICECURVE     = '1.3'; // 1.0 Basis-Kurve, 1.1 + components/vat/tibberEnergy/tibberTax, 1.2 + contractType, 1.3 + provider/energyNet, vat immer
    private const CONTRACT_TARIFFCONFIG   = '1.3'; // 1.0 fixe Positionen, 1.1 + campaigns, 1.2 + contractType, 1.3 + provider
    private const CONTRACT_ACTIVECONTROLS = '2.2'; // 1.0 deviceId immer 0 (int), 2.0 = echte Tibber-vehicleId/batteryId (string), 2.1 + contractType, 2.2 managedBy = Anbieter
    private const CONTRACT_SETVEHICLESETTING = '1.0';
    private const CONTRACT_DECOMPOSEPRICE = '1.0';
    private const CONTRACT_FLEXDEVICES = '1.3'; // 1.0 Basis, 1.1 + contractType, 1.2 + state/stateReason/updatedAt, 1.3 + provider

    // Selbstbeschreibung der Verträge (SUITE.md "Fremdanbindung: Module anderer Autoren", 20.11.2026):
    // `contractType` benennt die Art der Quelle, damit Konsumenten (EMS) Verträge auch ohne Kenntnis
    // der Modul-GUID finden. Additiv zu `contractVersion` (Minor-Erhöhung, kein Bruch). Bei Listen-
    // Verträgen je Eintrag, bei Map-Verträgen oben - dieselbe Platzierungsregel wie contractVersion.
    private const CONTRACT_TYPE_PRICE  = 'price';
    private const CONTRACT_TYPE_TARIFF = 'tariff';
    private const CONTRACT_TYPE_FLEX   = 'flex';

    // Formular-Konvention (SUITE.md "Einheitliche Formular-Optik") - NEWS_VERSION bei jedem
    // Release mit nutzerrelevanten Änderungen synchron zur library.json-Version halten.
    private const NEWS_VERSION = '2.16.0';

    // Stromanbieter (seit 2.15.0). 'tibber' ist der bisherige Betrieb und bleibt die Voreinstellung.
    private const PROVIDERS = ['tibber', 'octopus', 'ostrom'];
    // Intelligent Octopus: geplante Ladeabschnitte alle 5 Minuten abfragen (Preise: alle 20 Minuten)
    private const PROVIDER_DISPATCH_MS = 300000;
    // Elemente des Formulars, die nur für Tibber gelten (Grid Rewards, Tarifzerlegung, Zugangsschlüssel)
    private const TIBBER_ONLY_ELEMENTS = ['Active', 'Email', 'AppStatus', 'AppLoginRow', 'Home_ID', 'PanelTariff', 'PanelWallbox', 'PanelRules', 'PanelSim',
        'PriceTokenIntro', 'TokenStatus', 'TokenRow', 'PriceHomeStatus','PriceHomeID', 'PriceReloadButton', 'TileHint', 'BtnReloadHomes'];
    private const FORUM_THREAD_URL = 'https://community.symcon.de/t/modul-tibber-grid-rewards-grid-reward-signal-wallbox-ems-aufbereitung-fuer-ip-symcon/143996';

    // Verbund-Konvention "Über dieses Modul" (SUITE.md Punkt 5) - main trägt seit 2.9.3 den
    // PolyForm-Text (Branch ems-integration entfällt, alle Betas sind Stable).
    private const LICENSE_URL = 'https://github.com/DG65/NRGTibberGridRewards/blob/main/LICENSE';
    private const PAYPAL_URL = 'https://paypal.me/DietmarGureth';

    // Farbe der 🔗-Zeilen ("automatisch übernommen", SUITE.md "Wert kommt automatisch"); -1 = Standardfarbe.
    private const COLOR_AUTO = 0x2E8B3D;

    // Allowlist für SetVehicleSetting() - bewusst KEIN generischer Freitext-Schreibzugriff auf
    // beliebige Tibber-Einstellungen, nur die per Netzwerk-Mitschnitt verifizierten vier Schlüssel
    // (EMS-Sitzung, 24.07.2026). Neue Schlüssel hier erst nach erneuter Verifikation ergänzen.
    private const ALLOWED_VEHICLE_SETTING_KEYS = [
        'online.vehicle.smartCharging.isEnabled',
        'online.vehicle.smartCharging.minChargeLimit',
        'online.vehicle.smartCharging.isChargingOnOverProductionEnabled',
        'online.vehicle.smartCharging.departureTimes.monday',
        'online.vehicle.smartCharging.departureTimes.tuesday',
        'online.vehicle.smartCharging.departureTimes.wednesday',
        'online.vehicle.smartCharging.departureTimes.thursday',
        'online.vehicle.smartCharging.departureTimes.friday',
        'online.vehicle.smartCharging.departureTimes.saturday',
        'online.vehicle.smartCharging.departureTimes.sunday',
    ];

    // Bundesweit gleiche Steuern/Umlagen für die Rechnungsprüfung (ct/kWh netto, Stand Juni 2026).
    // Jährlich zu pflegen; netzgebietsspezifische Größen stehen dagegen im Instanzformular.
    private const TAX_STAND        = '2026-06';
    private const TAX_STROMSTEUER  = 2.05;   // Stromsteuer
    private const TAX_OFFSHORE     = 0.941;  // Offshore-Netzumlage
    private const TAX_KWK          = 0.446;  // KWK-Umlage
    private const TAX_STROMNEV19   = 1.56;   // §19-StromNEV-Umlage
    private const VAT_PERCENT      = 19.0;   // Mehrwertsteuer

    public function Create()
    {
        //Never delete this line!
        parent::Create();

        $this->RequireParent(self::WS_CLIENT_MODULE);

        // Formular-Konvention (SUITE.md "Einheitliche Formular-Optik", EMS-Auftrag 14.09.2026) —
        // Referenzimplementierung MeterHub (siehe dort für die volle Herleitung).
        $this->RegisterAttributeBoolean('PurposeIntroGone', false);
        $this->RegisterAttributeString('SeenNews', '');
        $this->RegisterAttributeBoolean('ForumHintGone', false);

        $this->RegisterPropertyBoolean('Active', false);
        $this->RegisterPropertyString('Email', '');
        // Passwort-Property dient NUR der einmaligen Formular-Eingabe (Verbund-Konvention Zugangsdaten):
        // ApplyChanges() übernimmt einen eingetragenen Wert sofort ins Attribut PasswordSecret und
        // leert die Property wieder - dauerhaft gespeichert wird nur das Attribut (nicht im Formular
        // sichtbar). Grund, das Passwort trotzdem dauerhaft zu halten: der App-Login wird für den
        // JWT-Refresh wiederholt gebraucht, nicht nur einmalig.
        $this->RegisterPropertyString('Password', '');
        $this->RegisterAttributeString('PasswordSecret', '');
        // Entwurf des Einrichtungsassistenten bzw. eines Anmeldefensters (bis "Übernehmen"), siehe libs/SetupAssistant.php
        $this->RegisterAttributeString('AssistantDraft', '{}');
        // Assistent einmal mit "OK" abgeschlossen: dann öffnet er sich nicht mehr von selbst
        $this->RegisterAttributeBoolean('AssistantDone', false);
        // Prüfsummen der zuletzt übernommenen Alt-Eigenschaften Password/PriceApiToken
        $this->RegisterAttributeString('PasswordPropHash', '');
        $this->RegisterAttributeString('TokenPropHash', '');
        $this->RegisterPropertyString('Home_ID', '0');

        // Wallbox-Wirkleistung aggregieren
        $this->RegisterPropertyString('Wallboxes', '[]');
        $this->RegisterPropertyFloat('ChargingThreshold', 100.0);
        $this->RegisterPropertyInteger('MaxAge', 120);

        // Generisches Bedingungs-Regelwerk "Wenn -> Dann" (Vorbild/Portierung: StromGedachtWidget).
        // Jede Regel: beliebig viele UND-Bedingungen (Conditions) über die eigenen Variablen dieser
        // Instanz + beliebig viele Aktionen (Actions), die beim Erfüllen ausgeführt werden. Tibber-
        // Erweiterung ggü. StromGedacht: mehrere Actions pro Regel (dort nur eine) – ein Grid-Reward-
        // Übergang braucht typischerweise 2 Datenpunkte gleichzeitig (EMS-Modus + Leistung).
        $this->RegisterPropertyString('DataActions', '[]');
        $this->RegisterAttributeString('RuleState', '{}');
        $this->RegisterAttributeBoolean('DataActionsMigrated', false);
        // Werte-Nachschau-Helfer: zeigt die Profil-Werte einer Variable an, da IP-Symcon-Listen keine
        // pro-Zeile abhängigen Dropdowns unterstützen (jede Zeile könnte eine andere Zielvariable mit
        // anderem Profil haben). Die Kachel bietet dafür einen echten, interaktiven Regel-Editor.
        $this->RegisterPropertyInteger('LookupVariable', 0);

        // Legacy (bis 1.17.x) – nicht mehr im Formular, nur für die einmalige Migration nach
        // "DataActions" beim ersten Start dieser Version noch registriert.
        $this->RegisterPropertyString('Automations', '[]');
        $this->RegisterAttributeString('LastAppliedValues', '{}');
        $this->RegisterAttributeBoolean('EmsAutomationsMigrated', false);
        // Legacy (bis 1.15.x).
        $this->RegisterPropertyInteger('EmsModeVariable', 0);
        $this->RegisterPropertyInteger('EmsModeValue0', 0);
        $this->RegisterPropertyInteger('EmsModeValue1', 0);
        $this->RegisterPropertyInteger('EmsModeValue2', 0);
        $this->RegisterPropertyInteger('EmsModeValue3', 0);
        $this->RegisterPropertyInteger('EmsPowerVariable', 0);
        $this->RegisterPropertyInteger('EmsPowerFixed0', -1);
        $this->RegisterPropertyInteger('EmsPowerFixed1', -1);
        $this->RegisterPropertyInteger('EmsPowerFixed2', -1);
        $this->RegisterPropertyInteger('EmsPowerFixed3', -1);

        $this->RegisterAttributeString('JWT', '');
        $this->RegisterAttributeInteger('JWT_Exp', 0);
        $this->RegisterAttributeString('Homes', '');
        $this->RegisterAttributeInteger('Parent_IO', 0);
        $this->RegisterAttributeInteger('WTCounter', 0); // ungenutzt seit 2.11.1 (Altlast; Relogin-Zähler entfallen, siehe ReloginSequence)
        $this->RegisterAttributeInteger('WsFehler', 0);  // Neuverbindungsversuche seit dem letzten Abbruch (SUITE.md Nr. 27)
        $this->RegisterAttributeFloat('LastEnergyTs', 0.0);
        $this->RegisterAttributeFloat('LastPower', 0.0);
        $this->RegisterAttributeString('EnergyDayMarker', '');
        $this->RegisterAttributeString('EnergyMonthMarker', '');
        $this->RegisterAttributeString('EnergyLast', '{}');
        $this->RegisterAttributeBoolean('EventActive', false);
        // Letzter ECHTER (nicht simulierter) Status – ermöglicht ein sauberes Beenden der Simulation
        $this->RegisterAttributeString('LastRealStatus', '{}');
        // Rohantworten der letzten Speicherprüfung (libs/BatteryProbe.php)
        $this->RegisterAttributeString('BatteryProbe', '{}');
        // Zeitpunkt (Unix) des letzten echten Statusempfangs - Frischemarke `updatedAt` in GetFlexDevices() (0 = noch keiner)
        $this->RegisterAttributeInteger('LastRealStatusAt', 0);
        // Seit-wann-Tracking je Flex-Gerät (Schlüssel "vehicle:<id>"/"battery:<id>") für
        // GetActiveControls(): Tibbers API liefert nur den Momentanzustand, kein "seit wann"-Feld.
        $this->RegisterAttributeString('FlexDeviceSince', '{}');

        // eindeutige Subscription-ID je Instanz
        $this->RegisterPropertyInteger('SubID', rand(1000, 9999));

        // Preiskurve über die offizielle Tibber-API (Personal Access Token) – bewusst unabhängig von
        // "Active"/Email/Password: läuft auch, wenn Grid Rewards gar nicht genutzt wird.
        // Property dient wie bei Password NUR der einmaligen Eingabe, dauerhaft gespeichert wird
        // ausschließlich das Attribut PriceApiTokenSecret (Verbund-Konvention Zugangsdaten).
        $this->RegisterPropertyString('PriceApiToken', '');
        $this->RegisterAttributeString('PriceApiTokenSecret', '');
        $this->RegisterPropertyString('PriceHomeID', '0');
        // Preisauflösung: 'auto' (viertelstündlich mit Rückfall auf stündlich), 'quarter', 'hourly'.
        $this->RegisterPropertyString('PriceResolution', 'auto');
        // Archivierung des Preisverlaufs (Grundlage für eine spätere Rechnungsprüfung).
        $this->RegisterPropertyBoolean('ArchivePrice', false); // ungenutzt seit 2.12.0 (Archivierung nur noch per Knopf, SUITE.md Punkt 19/29)

        // Demo-Override für GetPriceCurve() (Dashboard-Anfrage, 01.09.2026, für demo.gureth.eu):
        // ersetzt die ECHTE Preiskurve durch eine manuell gesetzte, NUR wenn dieses Property explizit
        // aktiviert ist - Property statt Attribut, damit der Zustand im Formular sichtbar ist (bewusst
        // KEIN verstecktes Feature, gerade weil es die reale Preislogik übersteuert). Default false,
        // die echte, produktive Instanz hat das nie an.
        $this->RegisterPropertyBoolean('DemoOverrideEnabled', false);
        // Formular: Aufbau (SUITE.md 3a): Liste {Key, Panel, Opened, Closed, Hidden, Pos}
        $this->RegisterPropertyString('FormLayout', '[]');
        $this->RegisterAttributeString('DemoPriceCurve', '[]');

        // Tarif- & Netzentgelt-Zerlegung (Rechnungsprüfung): schaltet die components-Aufschlüsselung
        // in GetPriceCurve frei. Werte netzgebietsspezifisch (ins Formular), Vorbelegung = Beispiel
        // E-Werk Netze GmbH (vormals Überlandwerk Mittelbaden) für die Erstinbetriebnahme.
        $this->RegisterPropertyBoolean('TariffEnabled', false);
        $this->RegisterPropertyFloat('PriceBeschaffung', 1.81);   // Tibber §4-Aufschlag, ct/kWh netto
        $this->RegisterPropertyFloat('PriceKonzession', 1.32);    // Konzessionsabgabe, ct/kWh netto
        // Netzentgelt §14a Modul 3, drei Zeittarif-Stufen (ct/kWh netto)
        $this->RegisterPropertyFloat('NetzHT', 10.35);
        $this->RegisterPropertyFloat('NetzST', 7.01);
        $this->RegisterPropertyFloat('NetzNT', 0.70);
        // Zeitfenster je Stufe (mehrere je Stufe erlaubt): [{From:"HH:MM",To:"HH:MM",Band:"HT|ST|NT"}]
        $this->RegisterPropertyString('NetzWindows', json_encode([
            ['From' => '00:00', 'To' => '06:00', 'Band' => 'NT'],
            ['From' => '06:00', 'To' => '16:30', 'Band' => 'ST'],
            ['From' => '16:30', 'To' => '20:30', 'Band' => 'HT'],
            ['From' => '20:30', 'To' => '00:00', 'Band' => 'ST'],
        ]));
        // Modul-3-Gültigkeit je Quartal (Ja/Nein). Gesetzlich mind. 2 von 4; in "Nein"-Quartalen gilt
        // stattdessen der normale Arbeitspreis (NetzArbeitspreis).
        $this->RegisterPropertyBoolean('Modul3Q1', true);
        $this->RegisterPropertyBoolean('Modul3Q2', true);
        $this->RegisterPropertyBoolean('Modul3Q3', true);
        $this->RegisterPropertyBoolean('Modul3Q4', true);
        $this->RegisterPropertyFloat('NetzArbeitspreis', 7.01);   // ct/kWh netto, wenn Modul 3 im Quartal inaktiv
        // Fixe Positionen (nicht per kWh) – Konfig fürs Formular; fließen NICHT in components, sondern
        // in eine spätere getrennte Monatsrechnung.
        $this->RegisterPropertyFloat('NetzGrundpreisYear', 98.00);       // €/a
        // Default bewusst false: §14a-Teilnahme ist die Ausnahme, nicht die Regel. War vorher
        // fälschlich true (Dietmars eigene Anlage) - ein Nutzer ohne §14a hätte damit ungefragt
        // eine nicht zutreffende Reduzierung in seiner Preiszerlegung gehabt (Usability-Fund
        // 27.07.2026, analog zum EMS-Netzmesspunkte-Fund).
        $this->RegisterPropertyBoolean('Paragraph14aEnabled', false);
        $this->RegisterPropertyFloat('Paragraph14aReductionYear', 119.80); // €/a
        $this->RegisterPropertyFloat('TibberBaseFeeMonth', 5.03);          // €/Monat (Tibber-Grundgebühr)
        // Befristete Rabatte/Kampagnen (Tibber-Tarifartefakt): [{Label,AmountMonth(signiert,neg=Rabatt),
        // ValidFrom,ValidUntil als "TT.MM.JJJJ" (SUITE.md-Regel 9b) - strtotime() liest daneben
        // weiterhin klaglos das alte "JJJJ-MM-TT" ein (beide Formate isoliert getestet), Bestandsdaten
        // brauchen also keine Migration. Vorbelegt mit der realen Tibber-Grundgebühr-Aktion.
        $this->RegisterPropertyString('TariffCampaigns', json_encode([
            ['Label' => $this->Translate('Tibber base fee discount'), 'AmountMonth' => -5.03, 'ValidFrom' => '', 'ValidUntil' => '30.11.2027'],
        ]));

        $this->RegisterAttributeString('PriceHomes', '');
        // Hash des Tokens, mit dem die Home-Liste geholt wurde – erkennt einen Token-Wechsel.
        $this->RegisterAttributeString('PriceHomesToken', '');
        // Klartext, warum der letzte Abruf der Home-Liste nicht geklappt hat ('' = letzter Abruf in Ordnung).
        $this->RegisterAttributeString('PriceHomesError', '');
        $this->RegisterAttributeString('PriceCache', '{}');
        // Zeitpunkt des letzten Nachlade-VERSUCHS (auch bei Fehlschlag) – drosselt GetPriceCurve().
        $this->RegisterAttributeInteger('PriceLastTry', 0);
        // true, solange 'auto' wegen fehlender Viertelstunden ausweicht - für genau eine Warnung je Aussetzer
        $this->RegisterAttributeBoolean('PriceFallbackActive', false);

        // Stromanbieter (seit 2.15.0): 'tibber' (bisheriger Betrieb), 'octopus', 'ostrom'. Zugangsdaten der
        // weiteren Anbieter kommen NICHT über Eigenschaften, sondern über das Anmeldefenster (SUITE.md 9l) und
        // liegen nur in Attributen. Die Eigenschaft ProviderAccount hält nur die eigene Kontowahl.
        $this->RegisterPropertyString('Provider', 'tibber');
        $this->RegisterPropertyString('ProviderAccount', '0');
        $this->RegisterAttributeString('ProviderUser', '');
        $this->RegisterAttributeString('ProviderSecret', '');
        $this->RegisterAttributeString('ProviderSession', '{}');     // {token, exp}
        $this->RegisterAttributeString('ProviderAccounts', '[]');    // [{id, label, zip}]
        $this->RegisterAttributeString('ProviderError', '');         // Klartext des letzten Fehlers ('' = in Ordnung)
        $this->RegisterAttributeBoolean('ProviderLoginBlocked', false); // nach abgelehnter Anmeldung keine automatischen Versuche
        $this->RegisterAttributeString('ProviderInfo', '{}');        // {product, devices:[...], flexAt}
        $this->RegisterAttributeString('ProviderDispatches', '[]');  // geplante Ladeabschnitte (Intelligent Octopus)
        $this->RegisterAttributeString('ProviderCacheFor', 'tibber'); // zu welchem Anbieter PriceCache gehört

        $this->RegisterMessage(0, IPS_KERNELMESSAGE);

        // Timer
        $this->RegisterTimer('TokenRefresh', 0, 'TIBBERGR_TokenRefresh($_IPS[\'TARGET\']);');
        $this->RegisterTimer('StartWatchdog', 0, 'TIBBERGR_StartWatchdog($_IPS[\'TARGET\']);');
        $this->RegisterTimer('ReloginSequence', 0, 'TIBBERGR_ReloginSequence($_IPS[\'TARGET\']);');
        $this->RegisterTimer('WsReconnect', 0, 'TIBBERGR_WsReconnect($_IPS[\'TARGET\']);');
        $this->RegisterTimer('EnergyTick', 0, 'TIBBERGR_EnergyTick($_IPS[\'TARGET\']);');
        // Alle 20 Minuten neu abfragen – häufig genug, um die morgigen Preise (erscheinen meist
        // zwischen 13 und 14 Uhr) zeitnah zu übernehmen, ohne die Tibber-API unnötig zu belasten.
        $this->RegisterTimer('PriceRefresh', 0, 'TIBBERGR_PriceRefresh($_IPS[\'TARGET\']);');
        // Schaltet den aktuellen Preis exakt zum Slot-Wechsel um (aus dem Cache, ohne API-Aufruf).
        // Eigener Timer, weil das Abfrage-Raster (20 min) sonst den Zeitpunkt des Preiswechsels
        // verschmieren würde – für eine Rechnungsprüfung ist die exakte Stunde entscheidend.
        $this->RegisterTimer('PriceTick', 0, 'TIBBERGR_PriceTick($_IPS[\'TARGET\']);');
        // Geplante Ladeabschnitte des Anbieters (Intelligent Octopus), alle 5 Minuten
        $this->RegisterTimer('ProviderDispatch', 0, 'TIBBERGR_ProviderDispatchRefresh($_IPS[\'TARGET\']);');
    }

    public function Destroy()
    {
        //Never delete this line!
        parent::Destroy();
    }

    // ---------------------------------------------------------------------
    // Sichere Property-/Attribut-Leser (Fund: Dashboard-Sitzung, 13.09.2026)
    //
    // ReadPropertyXXX()/ReadAttributeXXX() liefern `false` statt des erwarteten Typs, wenn sie
    // aufgerufen werden, während die Instanz gerade neu geladen wird (Kernel-Runlevel noch nicht
    // KR_READY bzw. die Instanz zwischen zwei Modul-Updates kurz nicht existiert) - reale
    // Absturzkette live beobachtet: TIBBERGR_GetDataActions() (extern von der Kachel aufgerufen)
    // -> json_decode(false, true) -> TypeError, da json_decode() strikt einen String verlangt.
    // Betrifft strukturell JEDEN der zahlreichen ReadPropertyString/-Integer/-Float/-Boolean- bzw.
    // ReadAttributeXXX-Aufrufe in dieser Klasse, nicht nur die eine zufällig zuerst aufgefallene
    // Stelle (siehe schon GetPasswordSecret()/GetPriceApiToken() in 2.8.6 für dasselbe Muster bei
    // Attributen) - deshalb hier als generische Wrapper statt an jeder Konsumstelle einzeln
    // gecastet. Type-Casts von `false` sind isoliert getestet: (int)/(float)/(string) liefern
    // saubere Nullwerte, kein Sonderfall nötig.
    private function ReadPropertyStringSafe(string $Name): string
    {
        return (string) $this->ReadPropertyString($Name);
    }

    private function ReadPropertyIntegerSafe(string $Name): int
    {
        return (int) $this->ReadPropertyInteger($Name);
    }

    private function ReadPropertyFloatSafe(string $Name): float
    {
        return (float) $this->ReadPropertyFloat($Name);
    }

    private function ReadPropertyBooleanSafe(string $Name): bool
    {
        return (bool) $this->ReadPropertyBoolean($Name);
    }

    private function ReadAttributeStringSafe(string $Name): string
    {
        return (string) $this->ReadAttributeString($Name);
    }

    private function ReadAttributeIntegerSafe(string $Name): int
    {
        return (int) $this->ReadAttributeInteger($Name);
    }

    private function ReadAttributeFloatSafe(string $Name): float
    {
        return (float) $this->ReadAttributeFloat($Name);
    }

    private function ReadAttributeBooleanSafe(string $Name): bool
    {
        return (bool) $this->ReadAttributeBoolean($Name);
    }

    public function ApplyChanges()
    {
        //Never delete this line!
        parent::ApplyChanges();

        // Standard-Darstellung erzwingen (räumt evtl. aus 1.1.0 verbliebenen HTML-SDK-Typ auf)
        $this->SetVisualizationType(0);

        // Alt-Eigenschaften (Password/PriceApiToken) in die Attribute übernehmen, ohne sie zu verändern, und
        // die Zugangsdaten aus dem Assistenten bzw. Anmeldefenster übernehmen, wenn sie zu den Einstellungen passen.
        $this->AdoptCredentialProperties();
        $this->AssistantAdopt();

        // Einmalige Migrationen (lösen bei Bedarf selbst ein erneutes ApplyChanges aus – dann hier
        // abbrechen): zuerst die sehr alten EMS-Felder (bis 1.15.x) nach "Automations", danach das
        // v1.16/1.17-Format nach dem neuen Bedingungs-Regelwerk "DataActions".
        if ($this->MigrateLegacyEmsConfig()) {
            return;
        }
        if ($this->MigrateAutomationsToDataActions()) {
            return;
        }

        $this->ApplyRuntime();
    }

    /**
     * Bringt Variablen, Timer, Status und Verbindungen auf den Stand der Einstellungen und Zugangsdaten.
     * Aufgerufen aus ApplyChanges() und nach einer Anmeldung im Formular (dann ohne ApplyChanges, SUITE.md 9l).
     */
    private function ApplyRuntime(): void
    {
        $this->RegisterProfiles();

        // Preiskurve (offizielle API) – bewusst UNABHÄNGIG vom Grid-Rewards-Teil unten: läuft auch,
        // wenn "Active" aus ist oder keine App-Zugangsdaten hinterlegt sind.
        $this->ApplyPriceChanges();

        // Anderer Stromanbieter als Tibber: Grid Rewards gibt es dort nicht. Den Zustand setzt
        // ApplyPriceChanges() (-> ProviderApplyState); hier nur die Tibber-Teile stilllegen.
        if ($this->ActiveProvider() !== 'tibber') {
            $this->SetTimerInterval('TokenRefresh', 0);
            $this->SetTimerInterval('StartWatchdog', 0);
            $this->SetTimerInterval('ReloginSequence', 0);
            $this->SetTimerInterval('WsReconnect', 0);
            $this->SetTimerInterval('EnergyTick', 0);
            $this->WriteAttributeInteger('WsFehler', 0);
            // war die Verbindung zu Tibber noch offen (Wechsel des Anbieters), den WebSocket-Client schließen
            $parentId = (int) (@IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0);
            if ($parentId > 0 && @IPS_InstanceExists($parentId) && @IPS_GetProperty($parentId, 'Active')) {
                $this->UpdateConfigurationForParent();
            }
            return;
        }

        if (!$this->GridRewardsEnabled()) {
            $this->SetTimerInterval('TokenRefresh', 0);
            $this->SetTimerInterval('StartWatchdog', 0);
            $this->SetTimerInterval('ReloginSequence', 0);
            $this->SetTimerInterval('WsReconnect', 0);
            $this->WriteAttributeInteger('WsFehler', 0);
            $this->SetTimerInterval('EnergyTick', 0);
            $this->SetStatus(104); // inaktiv
            return;
        }

        if ($this->ReadPropertyStringSafe('Email') === '' || $this->GetPasswordSecret() === '') {
            $this->SetStatus(201); // keine Zugangsdaten
            return;
        }

        // Login (nur falls Token fehlt/abgelaufen)
        if (!$this->EnsureToken()) {
            $this->SetStatus(210); // Login fehlgeschlagen
            return;
        }

        // Homes laden (für Dropdown im Formular)
        $this->GetHomesData();

        if ($this->ReadPropertyStringSafe('Home_ID') === '0' || $this->ReadPropertyStringSafe('Home_ID') === '') {
            $this->SetStatus(202); // kein Home gewählt
            return;
        }

        $this->SetStatus(102);
        $this->RegisterVariables();

        $this->RegisterMessageParent();
        $this->UpdateConfigurationForParent();
        // Steht der Client schon im Fehlerstatus, kommt kein Statuswechsel mehr - selbst einen Versuch planen.
        if (IPS_GetKernelRunlevel() === KR_READY && $this->ParentInError() && $this->ReadAttributeIntegerSafe('WsFehler') === 0) {
            $this->ReconnectPlan();
        }
        $this->ScheduleTokenRefresh();

        // Wallbox-Aggregation einrichten
        $this->RegisterWallboxMessages();
        $this->AccumulateEnergyCounters(); // Zähler-Basis setzen (kein Delta über die Downtime)
        $this->WriteAttributeFloat('LastEnergyTs', microtime(true));
        // Baseline ohne Auslösen: verhindert Fehlauslösung einer Regel direkt nach dem Übernehmen,
        // falls ihre Bedingung zufällig schon erfüllt ist (Vorbild StromGedachtWidget).
        $this->SumWallboxes(false);
        $this->WriteAttributeFloat('LastPower', (float) $this->GetValueSafe('WallboxPowerTotal'));
        $this->UpdateKPI();
        $this->SetTimerInterval('EnergyTick', $this->ReadAttributeBooleanSafe('EventActive') ? 30000 : 0);
    }

    /**
     * Formular-Konvention (SUITE.md "Einheitliche Formular-Optik", EMS-Auftrag 14.09.2026,
     * Referenzimplementierung MeterHub) - steht ganz vorn, noch vor dem News-Panel, einmalig
     * dismissible (kein Versionsbezug, anders als das News-Panel).
     */
    private function PurposeIntro(): ?array
    {
        if ($this->ReadAttributeBooleanSafe('PurposeIntroGone')) {
            return null;
        }
        return [
            'type' => 'ExpansionPanel', 'name' => 'PurposeIntroPanel', 'expanded' => true,
            'caption' => '👋  What is this module for?',
            'items' => [
                ['type' => 'Label', 'caption' => 'Electricity provider: besides Tibber (price curve and Grid Rewards) the module can read the price curve of Octopus Energy Germany and Ostrom (beta). Choose your provider at the top of the form. Everything about Grid Rewards below applies to Tibber only.'],
                ['type' => 'Label', 'caption' => 'Tibber Grid Rewards shows when Tibber itself controls your vehicle or home battery (Grid Rewards) — as Symcon variables you can use for your own automations. It deliberately complements the “Tibber V.2” module, which covers your consumption/live measurement.'],
                ['type' => 'Label', 'caption' => 'The benefit: your EMS or your own automations learn when Tibber is currently rewarding grid surplus (your car/battery charges from the grid) or relieving grid shortage (curtailment) — and can react to it instead of working against Tibber.'],
                ['type' => 'Label', 'caption' => 'Optional, independent of Grid Rewards: the complete Tibber end-customer price curve for price-driven automations, and setting a departure time/charge target preference directly in Tibber’s own smart charging.'],
                ['type' => 'Button', 'caption' => 'Understood – do not show again', 'onClick' => 'TIBBERGR_AckPurposeIntro($id);'],
            ],
        ];
    }

    public function AckPurposeIntro(): void
    {
        $this->WriteAttributeBoolean('PurposeIntroGone', true);
        $this->UpdateFormField('PurposeIntroPanel', 'visible', false);
    }

    /** Aufgeklappt und pro Version einmalig bestätigbar — Formular-Konvention, siehe PurposeIntro(). */
    private function NewsBanner(): ?array
    {
        if ($this->ReadAttributeStringSafe('SeenNews') === self::NEWS_VERSION) {
            return null;
        }
        return [
            'type' => 'ExpansionPanel', 'name' => 'NewsPanel', 'expanded' => true,
            'caption' => '🆕  New in this version',
            'items' => [
                ['type' => 'Label', 'caption' => '• 🧙 New: a setup assistant (from Symcon 9.1) guides you through provider, sign-in and home. It opens by itself for a new instance, otherwise with the button “Setup assistant”. Tibber password and access token are now entered in sign-in windows instead of form fields; stored access data is kept.'],
                ['type' => 'Label', 'caption' => '• 🆕 New: more electricity providers. Besides Tibber the module now reads the price curve of Octopus Energy Germany and Ostrom (both still in beta - please report what you observe). Octopus also reports the planned charging periods of Intelligent Octopus. Choose the provider at the top of the form; Grid Rewards, price breakdown, wallbox and rules remain Tibber-only. The module is now called “NRG-Stack Electricity Provider”; existing Tibber instances keep working unchanged.'],
                ['type' => 'Label', 'caption' => '• 🔧 Price curve: with “Automatic”, a brief outage of the quarter-hourly query no longer replaces the quarter-hourly curve with hourly values.'],
                ['type' => 'Label', 'caption' => '• 🔧 Price curve: if loading the home list fails, the form now says why (access token rejected, no connection, no home for this access) instead of only “no home found”. Spaces copied along with the access token are removed, and an existing list is kept.'],
                ['type' => 'Label', 'caption' => '• 📈 Archiving: the module no longer enables archiving of the price by itself. The tick “Archive price history” is replaced by the button “📈 Enable archiving of the price” in the panel “Price curve” (Symcon store guideline: logging belongs to the user). Archiving that is already running is not affected.'],
                ['type' => 'Label', 'caption' => '• 🔧 Connection: if the connection to Tibber drops and stays in an error state, the module now reconnects by itself (5 s, 10 s, 20 s … up to 5 min). Before, it could stay disconnected until the next restart.'],
                ['type' => 'Label', 'caption' => '• 🌍 New: the module now speaks German and English — the configuration form, the status texts and the tile follow the Symcon language.'],
                ['type' => 'Label', 'caption' => '• 🆕 Set departure time/charge target: TIBBERGR_SetVehicleSetting() writes a preference (departure time per weekday, minimum charge level, smart charging on/off) directly into Tibber’s own algorithm — for EMS/automations, no form field of its own.'],
                ['type' => 'Label', 'caption' => '• 🆕 Invoice check: TIBBERGR_DecomposePrice() breaks a historical price down into exchange price/procurement/grid fee/taxes — helpful if you want to recalculate your Tibber invoice.'],
                ['type' => 'Label', 'caption' => '• ⚠️🆕 New tick “Demo override active” (panel “🎭 Demo mode”): NOT for normal operation — only for demo/test instances that should show a manually set price curve instead of real data.'],
                ['type' => 'Label', 'caption' => '• 🔧 TIBBERGR_GetActiveControls(): “deviceId” now returns Tibber’s real device identifier instead of always “0” — useful when several vehicles/batteries take part in Grid Rewards.'],
                ['type' => 'Label', 'caption' => '• 🔧 New: TIBBERGR_GetFlexDevices() returns ALL vehicles/batteries taking part in Grid Rewards (not just the currently active ones) — the basis for the EMS to assign a wallbox/vehicle to a Tibber device.'],
                ['type' => 'Label', 'caption' => '• 🪟 New: choose the form layout yourself - in the panel “🪟 Form: layout” you set for each section whether it is expanded, collapsed or hidden when the form opens and at which position it appears.'],
                ['type' => 'Label', 'caption' => '• Date fields (campaign validity) now show DD.MM.YYYY instead of YYYY-MM-DD.'],
                ['type' => 'Button', 'caption' => 'Understood – do not show again', 'onClick' => 'TIBBERGR_AckNews($id);'],
            ],
        ];
    }

    public function AckNews(): void
    {
        $this->WriteAttributeString('SeenNews', self::NEWS_VERSION);
        $this->UpdateFormField('NewsPanel', 'visible', false);
    }

    /** Symcon-Forum-Hinweis — einmalig dismissible, kein Versionsbezug, siehe PurposeIntro(). */
    private function ForumHint(): ?array
    {
        if ($this->ReadAttributeBooleanSafe('ForumHintGone')) {
            return null;
        }
        return [
            'type' => 'ExpansionPanel', 'name' => 'ForumHintPanel', 'expanded' => true,
            'caption' => '💬  Feedback in the Symcon forum',
            'items' => [
                ['type' => 'Label', 'caption' => 'Feedback on this module is explicitly welcome in the community thread.'],
                ['type' => 'Button', 'caption' => 'To the forum thread', 'onClick' => "echo '" . self::FORUM_THREAD_URL . "';", 'link' => true],
                ['type' => 'Button', 'caption' => 'Understood – do not show again', 'onClick' => 'TIBBERGR_AckForumHint($id);'],
            ],
        ];
    }

    public function AckForumHint(): void
    {
        $this->WriteAttributeBoolean('ForumHintGone', true);
        $this->UpdateFormField('ForumHintPanel', 'visible', false);
    }

    /**
     * Verbund-Konvention "Über dieses Modul" (SUITE.md Punkt 5) - Wortlaut verbundweit identisch
     * ("Variante A"), bewusst NICHT dismissible (Lizenz ist kein einmaliger Hinweis).
     */
    private function LicenseHint(): array
    {
        return [
            'type' => 'ExpansionPanel', 'expanded' => false,
            'caption' => '🧡  About this module',
            'items' => [
                ['type' => 'Label', 'caption' => 'Born out of genuine enthusiasm for my own installation — and a few evenings of typing. Still: hobby software or not, this is intellectual property and real work went into it.'],
                ['type' => 'Label', 'caption' => 'License: PolyForm Noncommercial 1.0.0 — free for private and non-commercial use; commercial use needs a separate license from the rights holder.'],
                ['type' => 'Button', 'caption' => 'View license text', 'onClick' => "echo '" . self::LICENSE_URL . "';", 'link' => true],
                ['type' => 'Label', 'caption' => 'Commercial use or questions about the license? Just get in touch: dietmar@gureth.eu'],
                ['type' => 'Label', 'caption' => 'Do you like the module and still want to leave something? I would be happy about a small donation — completely voluntary, nothing owed in return.'],
                ['type' => 'Button', 'caption' => '☕  Donate via PayPal', 'onClick' => "echo '" . self::PAYPAL_URL . "';", 'link' => true],
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // Formular: Aufbau (SUITE.md 3a) - je Fachpanel aufgeklappt/zugeklappt/ausgeblendet + Position.
    // Stabile Schlüssel sind die "name"-Felder der Fachpanels in form.json (nicht die Caption).
    // ---------------------------------------------------------------------

    /** Name der Fachpanels in Standardreihenfolge (wie in form.json). */
    private const FORM_PANELS = ['PanelPrice', 'PanelTariff', 'PanelWallbox', 'PanelRules', 'PanelSim', 'PanelDemo'];

    /**
     * Reihenfolge und Aufklapp-Zustand der Fachpanels aus der Einstellung "FormLayout". Unbekannte oder
     * fehlende Einträge fallen auf Standard und Standardposition zurück.
     *
     * @param string[] $keys Schlüssel der vorhandenen Fachpanels in Standardreihenfolge
     * @return array key => ['open' => 'std'|'open'|'closed'|'hidden', 'pos' => int, 'idx' => int], in anzuwendender Reihenfolge
     */
    private function FormLayout(array $keys): array
    {
        $saved = json_decode($this->ReadPropertyStringSafe('FormLayout'), true);
        $by = [];
        foreach (is_array($saved) ? $saved : [] as $row) {
            if (is_array($row) && isset($row['Key'])) {
                $by[(string) $row['Key']] = $row;
            }
        }
        $out = [];
        foreach ($keys as $i => $k) {
            $r = $by[$k] ?? [];
            // Vorrang bei Widerspruch: ausgeblendet vor zugeklappt vor aufgeklappt, kein Haken = Standard
            $open = !empty($r['Hidden']) ? 'hidden' : (!empty($r['Closed']) ? 'closed' : (!empty($r['Opened']) ? 'open' : 'std'));
            $out[$k] = [
                'open' => $open,
                'pos'  => isset($r['Pos']) ? max(1, min(99, (int) $r['Pos'])) : $i + 1,
                'idx'  => $i,
            ];
        }
        uasort($out, function ($a, $b) { return [$a['pos'], $a['idx']] <=> [$b['pos'], $b['idx']]; });
        return $out;
    }

    /** Beschriftung ohne Klammerzusatz, z. B. "💶 Preiskurve (offizielle Tibber-API)" -> "💶 Preiskurve". */
    private function FormPanelName(string $caption): string
    {
        return trim((string) preg_replace('/\s*\(.*$/u', '', $caption));
    }

    /**
     * Wendet den gewählten Aufbau auf die Fachpanels an. Die Panels tauschen nur untereinander die Plätze,
     * freistehende Felder dazwischen bleiben, wo sie sind. Ausgeblendet heißt visible=false, nie weglassen
     * (die Werte bleiben erhalten und wirken weiter).
     *
     * @return array{0:array,1:array} [Elemente, Panel "Formular: Aufbau"]
     */
    private function ApplyFormLayout(array $elements): array
    {
        $slots = [];
        $panels = [];
        foreach ($elements as $i => $el) {
            if (is_array($el) && ($el['type'] ?? '') === 'ExpansionPanel' && in_array($el['name'] ?? '', self::FORM_PANELS, true)) {
                $slots[] = $i;
                $panels[$el['name']] = $el;
            }
        }
        $layout = $this->FormLayout(array_keys($panels));
        $order = array_keys($layout);
        foreach ($slots as $j => $slot) {
            $key = $order[$j];
            $panel = $panels[$key];
            $state = $layout[$key]['open'];
            if ($state === 'open') {
                $panel['expanded'] = true;
            } elseif ($state === 'closed') {
                $panel['expanded'] = false;
            } elseif ($state === 'hidden') {
                $panel['visible'] = false;
            }
            $elements[$slot] = $panel;
        }
        return [$elements, $this->LayoutPanel($layout, $panels)];
    }

    /** Wählbarer Aufbau des Formulars: je Fachpanel Aufklapp-Zustand beim Öffnen und Position. */
    private function LayoutPanel(array $layout, array $panels): array
    {
        $rows = [];
        $hidden = [];
        foreach ($layout as $key => $l) {
            $name = $this->FormPanelName((string) ($panels[$key]['caption'] ?? $key));
            $rows[] = ['Key' => $key, 'Panel' => $name, 'Opened' => $l['open'] === 'open', 'Closed' => $l['open'] === 'closed',
                'Hidden' => $l['open'] === 'hidden', 'Pos' => $l['pos']];
            if ($l['open'] === 'hidden') {
                $hidden[] = trim((string) preg_replace('/^[^\p{L}\p{N}]+/u', '', $name));
            }
        }
        $hiddenLine = $hidden
            ? [['type' => 'Label', 'caption' => sprintf($this->Translate('🙈 Hidden: %s — to show again, remove the tick under “Hidden”. Hidden sections keep working, only the display is missing.'), implode(', ', $hidden))]]
            : [];
        return [
            'type' => 'ExpansionPanel', 'expanded' => false,
            'caption' => $this->Translate('🪟  Form: layout') . ($hidden ? ' ' . sprintf($this->Translate('(%d hidden)'), count($hidden)) : ''),
            'items' => array_merge($hiddenLine, [
                ['type' => 'Label', 'caption' => 'Here you decide which sections are expanded when the form opens and in which order they appear. Symcon does not remember expanding and collapsing by itself, so this setting applies every time the form opens. It takes effect after “Apply” the next time the form is opened.'],
                ['type' => 'Label', 'caption' => 'No tick means “Default”: as the module intends it. Anyone who chooses “Collapsed” will not see new content there right away either. The position is a number; with equal numbers the default order is kept. “Hidden” removes a section from the display without it losing anything: its settings are kept and keep working (meant for sections you rarely need). To show it again, remove the tick under “Hidden” or click “Reset to default”. If several ticks are set, “Hidden” takes precedence over “Collapsed”, which takes precedence over “Expanded”. The sections at the top (purpose, news, documentation) and at the bottom (feedback, about this module) stay where they are and cannot be hidden.'],
                [
                    'type' => 'List', 'name' => 'FormLayout', 'caption' => 'Sections', 'rowCount' => count($rows), 'add' => false, 'delete' => false,
                    'loadValuesFromConfiguration' => false,
                    'values' => $rows,
                    'columns' => [
                        ['caption' => 'Section', 'name' => 'Panel', 'width' => 'auto', 'add' => ''],
                        ['caption' => 'Key', 'name' => 'Key', 'width' => '0px', 'visible' => false, 'add' => '', 'save' => true],
                        ['caption' => 'Expanded', 'name' => 'Opened', 'width' => '110px', 'add' => false, 'edit' => ['type' => 'CheckBox']],
                        ['caption' => 'Collapsed', 'name' => 'Closed', 'width' => '110px', 'add' => false, 'edit' => ['type' => 'CheckBox']],
                        ['caption' => '🙈 Hidden', 'name' => 'Hidden', 'width' => '130px', 'add' => false, 'edit' => ['type' => 'CheckBox']],
                        ['caption' => 'Position', 'name' => 'Pos', 'width' => '100px', 'add' => 1, 'edit' => ['type' => 'NumberSpinner', 'minimum' => 1, 'maximum' => 99]],
                    ],
                ],
                ['type' => 'Button', 'caption' => '↩️ Reset to default', 'onClick' => 'echo TIBBERGR_ResetFormLayout($id);'],
            ]),
        ];
    }

    /** Setzt Aufklapp-Zustand und Reihenfolge der Fachpanels im offenen Formular auf den Standard (gilt nach „Übernehmen“). */
    public function ResetFormLayout(): string
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $rows = [];
        $i = 0;
        foreach ($form['elements'] ?? [] as $el) {
            if (is_array($el) && ($el['type'] ?? '') === 'ExpansionPanel' && in_array($el['name'] ?? '', self::FORM_PANELS, true)) {
                $rows[] = ['Key' => $el['name'], 'Panel' => $this->FormPanelName((string) ($el['caption'] ?? $el['name'])),
                    'Opened' => false, 'Closed' => false, 'Hidden' => false, 'Pos' => ++$i];
            }
        }
        $this->UpdateFormField('FormLayout', 'values', json_encode($rows, JSON_UNESCAPED_UNICODE));
        return $this->Translate('ℹ️ Reset to default. Click “Apply” below to save.');
    }

    public function GetConfigurationForm()
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);

        // Formular-Konvention: "Wozu dieses Modul?"/"Was ist Neu" ganz vorn, Forum-Hinweis +
        // "Über dieses Modul" ganz hinten - array_filter entfernt die null-Einträge bereits
        // bestätigter Panels (LicenseHint() gibt nie null zurück, ist nicht dismissible).
        // Fachpanels nach dem gewählten Aufbau (SUITE.md 3a), Panel "Formular: Aufbau" davor.
        [$fachElements, $layoutPanel] = $this->ApplyFormLayout($form['elements']);
        $form['elements'] = array_values(array_filter(array_merge(
            [$this->PurposeIntro(), $this->NewsBanner()],
            $fachElements,
            [$layoutPanel, $this->ForumHint(), $this->LicenseHint()]
        )));

        // Anmeldefenster: Statuszeilen und vorbelegte E-Mail-Adresse
        $appStatus = $this->AppStatusText();
        $this->ReplaceFormElements($form['elements'], ['AppStatus'], function (array &$el) use ($appStatus) {
            $el['caption'] = $appStatus;
        });
        $tokenStatus = $this->TokenStatusText();
        $this->ReplaceFormElements($form['elements'], ['TokenStatus'], function (array &$el) use ($tokenStatus) {
            $el['caption'] = $tokenStatus;
        });
        $email = $this->ReadPropertyStringSafe('Email');
        foreach ($form['elements'] as &$row) {
            if (($row['name'] ?? '') === 'AppLoginRow') {
                $row['items'][0]['popup']['items'][1]['value'] = $email;
            }
        }
        unset($row);

        // Speicherprüfung: Schaltfläche nur, wenn Tibber für dieses Zuhause einen Speicher meldet
        $showProbe = $this->ActiveProvider() === 'tibber' && count($this->KnownBatteries()) > 0;
        $this->ReplaceFormElements($form['actions'], ['BtnProbeBattery'], function (array &$el) use ($showProbe) {
            $el['visible'] = $showProbe;
        });

        // Einrichtungsassistent (ab Symcon 9.1): Knopf vor der Anbieterwahl, Popup am Ende
        if ($this->AssistantAvailable()) {
            foreach ($form['elements'] as $i => $el) {
                if (($el['name'] ?? '') === 'Provider') {
                    array_splice($form['elements'], $i, 0, [['type' => 'Button', 'caption' => $this->Translate('🧙 Setup assistant'), 'onClick' => 'TIBBERGR_AssistantOpen($id);']]);
                    break;
                }
            }
            $form['elements'][] = $this->AssistantForm();
        }

        // Home-Dropdowns dynamisch füllen (Grid Rewards über die App-API, Preis-Zuhause über die
        // offizielle API - ein Personal Access Token kann andere/mehr Homes sehen als der App-Login).
        // WICHTIG: rekursiv patchen (ReplaceFormElements) - PriceHomeID liegt in einem
        // ExpansionPanel, eine Schleife nur über die oberste Ebene erreicht es nicht.
        $options = $this->BuildHomeOptions();
        $this->ReplaceFormElements($form['elements'], ['Home_ID'], function (array &$el) use ($options) {
            $el['options'] = $options;
        });
        $priceOptions = $this->BuildPriceHomeOptions();
        [$priceHomeLine, $priceHomeHide] = $this->PriceHomeFieldState();
        $this->ReplaceFormElements($form['elements'], ['PriceHomeID'], function (array &$el) use ($priceOptions, $priceHomeHide) {
            $el['options'] = $priceOptions;
            $el['visible'] = !$priceHomeHide;
        });
        $this->ReplaceFormElements($form['elements'], ['PriceHomeStatus'], function (array &$el) use ($priceHomeLine, $priceHomeHide) {
            $el['caption'] = $priceHomeLine;
            $el['color'] = $priceHomeHide ? self::COLOR_AUTO : -1;
        });

        // Werte-Nachschau: Profil-Werte der gewählten Variable als Text anzeigen (IP-Symcon-Listen
        // können keine pro-Zeile abhängigen Dropdowns, da jede Zeile eine andere Zielvariable mit
        // anderem Profil haben kann). Die Kachel bietet dafür einen echten Dropdown im Regel-Editor.
        $lookupText = $this->GetLookupValuesText();
        $this->ReplaceFormElements($form['elements'], ['LookupResult'], function (array &$el) use ($lookupText) {
            $el['caption'] = $lookupText;
        });

        // Tatsächlichen Archivierungszustand anzeigen (rekursiv, das Label liegt im Preis-Panel).
        $archiveText = $this->GetArchiveStatusText();
        $this->ReplaceFormElements($form['elements'], ['ArchiveStatus'], function (array &$el) use ($archiveText) {
            $el['caption'] = $archiveText;
        });

        // "Wenn Datenpunkt"-Spalte der Automationen-Liste mit den verfügbaren Quellen befüllen
        // (verschachtelt in einem ExpansionPanel -> rekursiv patchen).
        $sourceOptions = $this->getAutomationSourceOptions();
        $patch = function (array &$elements) use (&$patch, $sourceOptions) {
            foreach ($elements as &$element) {
                if (!is_array($element)) {
                    continue;
                }
                if (($element['name'] ?? '') === 'DataActions' && isset($element['columns']) && is_array($element['columns'])) {
                    foreach ($element['columns'] as &$col) {
                        if (($col['name'] ?? '') === 'Source') {
                            $col['edit']['options'] = $sourceOptions;
                        }
                    }
                    unset($col);
                }
                if (isset($element['items']) && is_array($element['items'])) {
                    $patch($element['items']);
                }
            }
            unset($element);
        };
        $patch($form['elements']);

        // Anbieter-Teile: Sichtbarkeit, Kontoauswahl, Statuszeile (zuletzt, damit die Sichtbarkeit Vorrang hat)
        $this->ApplyProviderToForm($form);

        return json_encode($form);
    }

    /**
     * Tatsächlicher Archivierungszustand der Preisvariable als Klartext fürs Formular. Nötig, weil die
     * Archivierung an mehreren Stellen eingeschaltet werden kann (Knopf hier, Archivierung direkt an
     * der Variable, Knopf in einem Partnermodul) - ohne Anzeige wüsste man nie, ob sie nun läuft.
     */
    private function GetArchiveStatusText(): string
    {
        $vid = @IPS_GetObjectIDByIdent('CurrentPrice', $this->InstanceID);
        if ($vid === false || $vid <= 0) {
            return $this->Translate('Status: the "Current price" variable does not exist yet - enter the token and select a home first.');
        }
        $archives = IPS_GetInstanceListByModuleID(self::ARCHIVE_MODULE);
        if (count($archives) === 0) {
            return $this->Translate('Status: no archive control found - archiving is not possible.');
        }
        return AC_GetLoggingStatus((int) $archives[0], $vid)
            ? $this->Translate('Status: archiving is ACTIVE - the price history is being recorded.')
            : $this->Translate('Status: archiving is NOT active - no price history is being recorded.');
    }

    /** Optionen des Grid-Rewards-Zuhause-Dropdowns aus der zwischengespeicherten App-API-Antwort. */
    private function BuildHomeOptions(): array
    {
        $options = [['caption' => $this->Translate('Please select'), 'value' => '0']];
        $raw = $this->ReadAttributeStringSafe('Homes');
        if ($raw === '') {
            return $options;
        }
        $homes = json_decode($raw, true);
        foreach (($homes['data']['me']['homes'] ?? []) as $home) {
            $options[] = ['caption' => $home['title'] ?? $home['id'], 'value' => (string) $home['id']];
        }
        return $options;
    }

    /** Optionen des Preis-Zuhause-Dropdowns aus der zwischengespeicherten Antwort der offiziellen API. */
    private function BuildPriceHomeOptions(): array
    {
        $options = [['caption' => $this->Translate('Please select'), 'value' => '0']];
        $raw = $this->ReadAttributeStringSafe('PriceHomes');
        if ($raw === '') {
            return $options;
        }
        $homes = json_decode($raw, true);
        foreach (($homes['data']['viewer']['homes'] ?? []) as $home) {
            $caption = $home['appNickname'] ?? ($home['address']['address1'] ?? $home['id']);
            $options[] = ['caption' => $caption, 'value' => (string) $home['id']];
        }
        return $options;
    }

    /**
     * Das für die Preiskurve geltende Zuhause: die eigene Auswahl, sonst - hat der Zugang genau ein
     * Zuhause - dieses. '0' = keins bestimmbar. Bewusst NICHT in die Property geschrieben (SUITE.md
     * "Wert kommt automatisch"): sonst würde der automatische Wert beim nächsten Übernehmen zur
     * eigenen Angabe und folgte späteren Änderungen am Zugang nicht mehr.
     */
    private function EffectivePriceHomeId(): string
    {
        $own = $this->ReadPropertyStringSafe('PriceHomeID');
        if ($own !== '' && $own !== '0') {
            return $own;
        }
        $homes = $this->BuildPriceHomeOptions(); // [0] ist der "Bitte wählen"-Platzhalter
        return (count($homes) === 2) ? (string) $homes[1]['value'] : '0';
    }

    /**
     * Zustand des Preis-Zuhause-Felds als [Zeile, Eingabefeld ausblenden?]. 🔗 automatisch (Feld weg),
     * ✏️ eigene Auswahl (Feld bleibt), ⚠️ mehrere ohne Auswahl, ℹ️ nichts verfügbar.
     */
    private function PriceHomeFieldState(): array
    {
        $homes = $this->BuildPriceHomeOptions();
        $own = $this->ReadPropertyStringSafe('PriceHomeID');
        $error = $this->ReadAttributeStringSafe('PriceHomesError');
        if ($error !== '' && $this->GetPriceApiToken() !== '') {
            return [sprintf($this->Translate('⚠️ Loading the home list failed: %s'), $error), false];
        }
        if ($own !== '' && $own !== '0') {
            $name = $own;
            foreach ($homes as $h) {
                if ((string) $h['value'] === $own) {
                    $name = (string) $h['caption'];
                }
            }
            return [sprintf($this->Translate('✏️ Home for the price curve: %s (own selection)'), $name), false];
        }
        if ($this->GetPriceApiToken() === '') {
            return [$this->Translate('ℹ️ Without an access token there is no price curve - enter the token first, then the home appears here.'), false];
        }
        if (count($homes) === 2) {
            return [sprintf($this->Translate('🔗 Home for the price curve: %s (automatic: the only home of this access)'), $homes[1]['caption']), true];
        }
        if (count($homes) > 2) {
            return [sprintf($this->Translate('⚠️ %d homes found for this access, but none selected - please choose one below, otherwise there is no price curve.'), count($homes) - 1), false];
        }
        return [$this->Translate('ℹ️ No homes loaded yet - click “Reload price home list”. Without a home there is no price curve.'), false];
    }

    /** Zieht Statuszeile und Sichtbarkeit des Preis-Zuhause-Felds im offenen Formular nach. */
    private function PushPriceHomeFieldState(): void
    {
        [$line, $hide] = $this->PriceHomeFieldState();
        $this->UpdateFormField('PriceHomeStatus', 'caption', $line);
        $this->UpdateFormField('PriceHomeStatus', 'color', $hide ? self::COLOR_AUTO : -1);
        $this->UpdateFormField('PriceHomeID', 'visible', !$hide);
    }

    /**
     * Verfügbare "Wenn"-Datenpunkte für das Bedingungs-Regelwerk: eine feste, kuratierte Auswahl der
     * eigenen Variablen dieser Instanz (Ident als "value", damit Regeln unabhängig von der jeweiligen
     * Objekt-ID bleiben – wichtig, falls die Instanz einmal neu angelegt wird).
     */
    private function getAutomationSourceOptions(): array
    {
        return [
            ['caption' => $this->Translate('Grid reward mode'), 'value' => 'GridRewardMode'],
            ['caption' => $this->Translate('Grid Reward active'), 'value' => 'Delivering'],
            ['caption' => $this->Translate('Status detail'), 'value' => 'StateReason'],
            ['caption' => $this->Translate('Wallbox charging'), 'value' => 'WallboxCharging'],
            ['caption' => $this->Translate('Wallbox data valid'), 'value' => 'DataValid'],
            ['caption' => $this->Translate('Wallbox power (total)'), 'value' => 'WallboxPowerTotal'],
        ];
    }

    /**
     * Button-Aktion: aktualisiert nur die Anzeige des Werte-Nachschau-Helfers (die Variable selbst ist
     * bereits als Property gespeichert, sobald sie ausgewählt und übernommen wurde).
     */
    public function ShowLookupValues(): void
    {
        $this->ReloadForm();
    }

    /**
     * Liefert die möglichen Werte der unter "Werte nachschlagen" gewählten Variable als lesbaren Text
     * (z. B. "0 = Gestoppt · 1 = Automatik · ..."), damit man sie in die Automationszeilen abtippen
     * kann, ohne die Werte an anderer Stelle nachsehen zu müssen.
     */
    private function GetLookupValuesText(): string
    {
        $targetID = $this->ReadPropertyIntegerSafe('LookupVariable');
        if ($targetID <= 0 || !IPS_VariableExists($targetID)) {
            return $this->Translate('Select a variable above, apply, then click "Show values".');
        }
        $options = json_decode($this->GetTargetValueOptions($targetID), true);
        if (!is_array($options) || count($options) === 0) {
            return $this->Translate('This variable has no fixed values - enter a number/text directly.');
        }
        $parts = [];
        foreach ($options as $o) {
            $parts[] = $o['v'] . ' = ' . $o['c'];
        }
        return implode('  ·  ', $parts);
    }

    /**
     * Mögliche Werte einer Variable als JSON [{v,c}] – zuerst über die IPS-9.0-Presentation
     * (Enumeration/Switch), dann über ein Legacy-Variablenprofil, zuletzt Boolean-Fallback (Ein/Aus).
     * Leeres Array = freie Eingabe. Wird sowohl für den Werte-Nachschau-Helfer im Formular als auch
     * für die Dropdowns im Regel-Editor der Kachel genutzt (dort per RequestAction abgefragt).
     */
    public function GetTargetValueOptions(int $VariableID): string
    {
        if ($VariableID <= 0 || !IPS_VariableExists($VariableID)) {
            return '[]';
        }
        $out = [];
        $var = IPS_GetVariable($VariableID);

        $pres = @IPS_GetVariablePresentation($VariableID);
        if (is_array($pres)) {
            $p = $pres['PRESENTATION'] ?? '';
            if ($p === VARIABLE_PRESENTATION_ENUMERATION) {
                $opts = json_decode((string) ($pres['OPTIONS'] ?? '[]'), true);
                if (is_array($opts)) {
                    foreach ($opts as $o) {
                        if (is_array($o) && isset($o['Value'])) {
                            $out[] = ['v' => $o['Value'], 'c' => (string) ($o['Caption'] ?? $o['Value'])];
                        }
                    }
                }
            }
            // VARIABLE_PRESENTATION_SWITCH hat kein CAPTION_ON/CAPTION_OFF (SUITE.md 9i, Tessie-Fund) -
            // ein eigener Ein/Aus-Klartext an einem Schalter läuft technisch über ENUMERATION, der obige
            // Zweig deckt das bereits ab.
        }

        if (count($out) === 0) {
            $profile = ($var['VariableCustomProfile'] !== '') ? $var['VariableCustomProfile'] : $var['VariableProfile'];
            if ($profile !== '' && IPS_VariableProfileExists($profile)) {
                foreach (IPS_GetVariableProfile($profile)['Associations'] as $a) {
                    $out[] = ['v' => $a['Value'], 'c' => (string) $a['Name']];
                }
            }
        }

        if (count($out) === 0 && (int) $var['VariableType'] === VARIABLETYPE_BOOLEAN) {
            $out = [['v' => 1, 'c' => 'Ein'], ['v' => 0, 'c' => 'Aus']];
        }
        return json_encode($out);
    }

    /**
     * Sucht Formularelemente per Name (auch verschachtelt in ExpansionPanel-"items") und wendet
     * darauf $callback an.
     */
    private function ReplaceFormElements(array &$elements, array $names, callable $callback): void
    {
        foreach ($elements as &$el) {
            if (isset($el['name']) && in_array($el['name'], $names, true)) {
                $callback($el);
            }
            if (isset($el['items']) && is_array($el['items'])) {
                $this->ReplaceFormElements($el['items'], $names, $callback);
            }
        }
        unset($el);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        // Zweite Sicherheitsebene zu den ReadPropertyXXXSafe()/ReadAttributeXXXSafe()-Wrappern
        // oben (bewährtes Muster aus der Dashboard-Sitzung, dort dasselbe Absturzbild bei
        // VM_UPDATE während eines Modul-Reloads): Nachrichten, die eintreffen, während der Kernel
        // noch nicht bereit ist oder diese Instanz gerade nicht existiert, werden ignoriert statt
        // mit potenziell unvollständigem Zustand verarbeitet zu werden.
        if (IPS_GetKernelRunlevel() !== KR_READY || !IPS_InstanceExists($this->InstanceID)) {
            return;
        }
        try {
            $this->MessageSinkInternal($Message, $Data);
        } catch (Throwable $e) {
            $this->SendDebug(__FUNCTION__, 'Ausnahme bei Message ' . $Message . ': ' . $e->getMessage(), 0);
        }
    }

    private function MessageSinkInternal($Message, $Data): void
    {
        switch ($Message) {
            case IM_CHANGESTATUS: // 10505 – Statuswechsel des Parent-I/O
                switch ($Data[0]) {
                    case IS_ACTIVE: // 102 – WebSocket verbunden
                        $this->SendDebug(__FUNCTION__, 'Parent aktiv – starte Autorisierung', 0);
                        $this->ReconnectSucceeded();
                        $this->StartAuthorization();
                        break;
                    case IS_INACTIVE: // 104 – WebSocket getrennt
                        $this->SendDebug(__FUNCTION__, 'Parent inaktiv', 0);
                        $this->SetTimerInterval('StartWatchdog', 0);
                        $this->SetTimerInterval('ReloginSequence', 0);
                        $this->SetTimerInterval('WsReconnect', 0);
                        $this->WriteAttributeInteger('WsFehler', 0);
                        break;
                    default:
                        // >= 200 (IS_EBASE): Fehlerstatus - der Client verbindet sich nicht zuverlässig selbst
                        // neu (SUITE.md Nr. 27), also selbst einen Versuch planen.
                        if ((int) $Data[0] >= IS_EBASE) {
                            $this->SendDebug(__FUNCTION__, 'Parent im Fehlerstatus ' . (int) $Data[0], 0);
                            $this->ReconnectPlan();
                        }
                        break;
                }
                break;
            case KR_READY:
                $this->SendDebug(__FUNCTION__, 'Kernel bereit', 0);
                if ($this->ParentInError() && $this->ReadAttributeIntegerSafe('WsFehler') === 0) {
                    $this->ReconnectPlan();
                }
                break;

            case VM_UPDATE: // Änderung einer Wallbox-Leistung oder -Energie
                $this->SumWallboxes();
                $this->EnergyStep();
                break;
        }
    }

    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        $payload = json_decode($data['Buffer'] ?? '', true);
        if (!is_array($payload)) {
            return;
        }

        switch ($payload['type'] ?? '') {
            case 'connection_ack':
                $this->SendDebug(__FUNCTION__, 'connection_ack – sende Subscribe', 0);
                $this->SubscribeData();
                break;

            case 'ping': // graphql-transport-ws Keepalive
                $this->SendToWS(json_encode(['type' => 'pong']));
                break;

            case 'next':
                // Watchdog zurücksetzen (Verbindung lebt)
                $this->SetTimerInterval('StartWatchdog', 60000);
                $status = $payload['payload']['data']['gridRewardStatus'] ?? null;
                if (is_array($status)) {
                    $this->WriteAttributeString('LastRealStatus', json_encode($status));
                    $this->WriteAttributeInteger('LastRealStatusAt', time());
                    $this->ProcessGridReward($status);
                } else {
                    $this->SendDebug(__FUNCTION__, 'next ohne gridRewardStatus: ' . json_encode($payload), 0);
                }
                break;

            case 'error':
                $this->SendDebug(__FUNCTION__, 'Fehler: ' . json_encode($payload), 0);
                break;

            case 'complete':
                // Subscription beendet – neu abonnieren
                $this->SendDebug(__FUNCTION__, 'complete – erneutes Subscribe', 0);
                $this->SubscribeData();
                break;
        }
    }

    /**
     * Button-Aktion: Zuhause-Liste neu laden (Login sicherstellen, Homes holen, Formular neu laden).
     */
    /**
     * Button-Aktion "Zuhause-Liste neu laden": gibt einen Ergebnistext zurück statt still zu bleiben
     * (Verbund-Konvention "Sichtbare Rückmeldung bei jeder Aktion", SUITE.md, 20.08.2026) - vorher lief
     * das Formular bei einem fehlgeschlagenen Login/leerer Antwort ohne jede sichtbare Reaktion durch.
     */
    public function UpdateHomes(): string
    {
        if ($this->ReadPropertyStringSafe('Email') === '' || $this->GetPasswordSecret() === '') {
            return $this->Translate('⚠️ No credentials (email/password) entered.');
        }
        if (!$this->EnsureToken()) {
            return $this->Translate('❌ Login failed - check email/password.');
        }
        $this->GetHomesData();
        $this->ReloadForm();
        $count = count($this->BuildHomeOptions()) - 1;
        if ($count <= 0) {
            return $this->Translate('⚠️ No home found.');
        }
        return sprintf($this->Translate('✅ %d home(s) found.'), $count);
    }

    // ---------------------------------------------------------------------
    // Authentifizierung (App-Login → JWT)
    // ---------------------------------------------------------------------

    private function EnsureToken(): bool
    {
        $token = $this->ReadAttributeStringSafe('JWT');
        $exp = $this->ReadAttributeIntegerSafe('JWT_Exp');
        if ($token !== '' && $exp - time() > 60) {
            return true;
        }
        return $this->Login();
    }

    private function Login(): bool
    {
        $body = json_encode([
            'email'    => $this->ReadPropertyStringSafe('Email'),
            'password' => $this->GetPasswordSecret(),
        ]);

        $result = $this->HttpPost(self::AUTH_URL, $body, false);
        if ($result === null) {
            $this->SendDebug(__FUNCTION__, 'Login-Anfrage fehlgeschlagen', 0);
            return false;
        }

        $token = $result['token'] ?? '';
        if ($token === '') {
            $this->SendDebug(__FUNCTION__, 'Kein Token in Login-Antwort: ' . json_encode($result), 0);
            return false;
        }

        $this->WriteAttributeString('JWT', $token);
        $this->WriteAttributeInteger('JWT_Exp', $this->DecodeJwtExp($token));
        $this->SendDebug(__FUNCTION__, 'Login erfolgreich, Token gültig bis ' . date('d.m.Y H:i', $this->ReadAttributeIntegerSafe('JWT_Exp')), 0);
        return true;
    }

    private function DecodeJwtExp(string $jwt): int
    {
        $parts = explode('.', $jwt);
        if (count($parts) < 2) {
            return time() + 3600;
        }
        $payload = json_decode($this->Base64UrlDecode($parts[1]), true);
        return (int) ($payload['exp'] ?? (time() + 3600));
    }

    private function Base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        return (string) base64_decode(strtr($data, '-_', '+/'));
    }

    public function TokenRefresh(): void
    {
        $this->SendDebug(__FUNCTION__, 'Token-Refresh', 0);
        if ($this->Login()) {
            $this->UpdateConfigurationForParent(); // neuer Authorization-Header → Reconnect
            $this->ScheduleTokenRefresh();
        }
    }

    private function ScheduleTokenRefresh(): void
    {
        $exp = $this->ReadAttributeIntegerSafe('JWT_Exp');
        // 5 Minuten vor Ablauf neu einloggen, mindestens in 60 s
        $seconds = max(60, $exp - time() - 300);
        $this->SetTimerInterval('TokenRefresh', $seconds * 1000);
    }

    // ---------------------------------------------------------------------
    // App-API: Homes
    // ---------------------------------------------------------------------

    private function GetHomesData(): void
    {
        $token = $this->ReadAttributeStringSafe('JWT');
        if ($token === '') {
            return;
        }
        $body = json_encode(['query' => '{ me { homes { id title } } }']);
        $result = $this->HttpPost(self::GQL_URL, $body, true);
        if ($result === null) {
            return;
        }
        $this->WriteAttributeString('Homes', json_encode($result));
        $this->SendDebug(__FUNCTION__, json_encode($result), 0);

        // Offenes Formular direkt nachziehen (siehe FetchPriceHomes) – ohne diesen Push bliebe das
        // Dropdown nach dem Übernehmen leer, bis man das Formular schließt und neu öffnet.
        $this->UpdateFormField('Home_ID', 'options', json_encode($this->BuildHomeOptions()));
    }

    // ---------------------------------------------------------------------
    // Offizielle Tibber-API: Endkunden-Preiskurve (Personal Access Token)
    //
    // Bewusst eine ZWEITE, unabhängige Anbindung neben der App-API oben: anderes Auth-Verfahren
    // (Bearer-Token statt E-Mail/Passwort-Login), andere URL, kein Token-Refresh nötig (Personal
    // Access Tokens laufen nicht ab). Deckt NUR die Preiskurve ab - Verbrauch/Live-Messung bleibt
    // bei "Tibber V.2", um keine Doppelung zu erzeugen.
    // ---------------------------------------------------------------------

    /**
     * Preis-Teil von ApplyChanges(): lädt bei Bedarf die Home-Liste (fürs Dropdown) und startet/stoppt
     * den Preis-Refresh-Timer. Läuft unabhängig vom Grid-Rewards-Status/-Fehlercode - ein falscher
     * oder fehlender PriceApiToken darf den Grid-Rewards-Teil nicht beeinflussen und umgekehrt.
     *
     * Hat der Zugang genau ein Zuhause und ist keins gewählt, gilt dieses (EffectivePriceHomeId()) -
     * ohne es als eigene Angabe in die Property zu schreiben.
     */
    private function ApplyPriceChanges(): void
    {
        $this->MaintainVariable('CurrentPrice', $this->Translate('Current price'), VARIABLETYPE_FLOAT, 'Tibber.PricePerKWh', 100, true);
        $this->MaintainVariable('CurrentPriceLevel', $this->Translate('Current price level'), VARIABLETYPE_STRING, '', 101, true);

        // Die gespeicherte Preiskurve gehört zu genau einem Anbieter: nach einem Wechsel nicht weiterverwenden.
        $provider = $this->ActiveProvider();
        if ($this->ReadAttributeStringSafe('ProviderCacheFor') !== $provider) {
            $this->WriteAttributeString('PriceCache', '{}');
            $this->WriteAttributeBoolean('PriceFallbackActive', false);
            $this->WriteAttributeString('ProviderCacheFor', $provider);
            $this->WriteAttributeString('ProviderDispatches', '[]');
            $this->WriteAttributeString('ProviderInfo', '{}');
        }
        if ($provider !== 'tibber') {
            $this->ProviderApplyState();
            return;
        }

        $token = $this->GetPriceApiToken();
        if ($token === '') {
            $this->SetTimerInterval('PriceRefresh', 0);
            $this->SetTimerInterval('PriceTick', 0);
            return;
        }

        // Home-Liste holen, wenn sie fehlt ODER der Token gewechselt hat (ein anderer Token kann
        // andere Zuhause sehen; sonst bliebe stumm die alte Liste stehen). FetchPriceHomes() merkt sich
        // den Token nur bei Erfolg - nach einem Fehlschlag wird beim nächsten Übernehmen erneut versucht.
        if ($this->ReadAttributeStringSafe('PriceHomes') === '' || $this->ReadAttributeStringSafe('PriceHomesToken') !== md5($token)) {
            $this->FetchPriceHomes();
        }

        if ($this->EffectivePriceHomeId() === '0') {
            $this->SetTimerInterval('PriceRefresh', 0);
            $this->SetTimerInterval('PriceTick', 0);
            return;
        }

        $this->FetchAndCachePriceCurve();
        $this->SetTimerInterval('PriceRefresh', 20 * 60 * 1000);
    }

    /**
     * Button-Aktion "Preis-Zuhause-Liste neu laden": gibt einen Ergebnistext zurück statt still zu
     * bleiben (Verbund-Konvention "Sichtbare Rückmeldung bei jeder Aktion", SUITE.md, 20.08.2026).
     */
    public function UpdatePriceHomes(): string
    {
        if ($this->GetPriceApiToken() === '') {
            return $this->Translate('⚠️ No access token (Personal Access Token) entered.');
        }
        $error = $this->FetchPriceHomes();
        $this->ReloadForm();
        if ($error !== '') {
            return '⚠️ ' . $error;
        }
        return sprintf($this->Translate('✅ %d home(s) found.'), count($this->BuildPriceHomeOptions()) - 1);
    }

    /**
     * Button-Aktion "Übernehmen erzwingen": liefert nur den lokalisierten Bestätigungstext, der
     * eigentliche `IPS_ApplyChanges($id)`-Aufruf steht direkt im `onClick` (Store-Checkliste Punkt 1:
     * `IPS_ApplyChanges` ist hier ausdrücklich erwünscht, kein Selbstpersistenz-Verstoß, weil es genau
     * den regulären Formular-Übernehmen-Vorgang auslöst statt eine Property ungefragt zu ändern).
     */
    public function ApplyChangesConfirmation(): string
    {
        return $this->Translate('✅ ApplyChanges() executed.');
    }

    /**
     * Holt die Zuhause des Preis-Zugangs. Nur eine Antwort mit mindestens einem Zuhause ersetzt die
     * gespeicherte Liste und merkt sich den Token. Bei Ablehnung, Verbindungsfehler, leerer oder
     * unerwarteter Antwort bleibt eine zum selben Token gehörende Liste stehen (eine Liste eines
     * ANDEREN Tokens wird verworfen, sie gehört nicht zu diesem Zugang). Der Grund steht in
     * PriceHomesError.
     *
     * @return string '' bei Erfolg, sonst die Fehlermeldung in Klartext
     */
    private function FetchPriceHomes(): string
    {
        $token = $this->GetPriceApiToken();
        if ($token === '') {
            return '';
        }
        [$result, $error] = $this->QueryPriceHomes($token);
        if ($error === '') {
            $this->WriteAttributeString('PriceHomes', json_encode($result));
            $this->WriteAttributeString('PriceHomesToken', md5($token));
        } elseif ($this->ReadAttributeStringSafe('PriceHomesToken') !== md5($token)) {
            $this->WriteAttributeString('PriceHomes', '');
            $this->WriteAttributeString('PriceHomesToken', '');
        }
        $this->WriteAttributeString('PriceHomesError', $error);

        // Das bereits geöffnete Formular direkt nachziehen: GetConfigurationForm() läuft nur beim
        // Öffnen, ohne diesen Push bliebe das Dropdown bis zum Schließen/Neuöffnen leer.
        $this->UpdateFormField('PriceHomeID', 'options', json_encode($this->BuildPriceHomeOptions()));
        $this->PushPriceHomeFieldState();
        return $error;
    }

    /**
     * Fragt die Zuhause eines Zugangsschlüssels ab, ohne etwas zu speichern.
     *
     * @return array{0:?array,1:string} [Antwort, Fehlermeldung in Klartext; '' = mindestens ein Zuhause]
     */
    private function QueryPriceHomes(string $token): array
    {
        $body = json_encode(['query' => '{ viewer { homes { id appNickname address { address1 } } } }']);
        $result = $this->HttpPost(self::PRICE_GQL_URL, $body, true, $token);
        $homes = is_array($result) ? ($result['data']['viewer']['homes'] ?? null) : null;
        if (is_array($homes) && count($homes) > 0) {
            $this->SendDebug(__FUNCTION__, json_encode($result), 0);
            return [$result, ''];
        }
        $this->SendDebug(__FUNCTION__, 'Abruf der Preis-Zuhause-Liste fehlgeschlagen: '
            . ($result === null ? $this->lastHttpError : json_encode($result)), 0);
        return [$result, $this->DescribePriceHomesFailure($result, $homes)];
    }

    /** Fehlermeldung in Klartext - unterscheidet abgelehnten Token, Verbindung, leere Liste, Sonstiges. */
    private function DescribePriceHomesFailure(?array $result, $homes): string
    {
        if ($result === null) {
            return sprintf($this->Translate('No connection to Tibber (%s).'), $this->lastHttpError !== '' ? $this->lastHttpError : '?');
        }
        $first = $result['errors'][0] ?? null;
        if (is_array($first)) {
            $message = substr((string) ($first['message'] ?? '?'), 0, 200);
            if (($first['extensions']['code'] ?? '') === 'UNAUTHENTICATED') {
                return sprintf($this->Translate('Tibber rejects the access token ("%s"). Please copy it again from developer.tibber.com (Personal Access Token, not the app password).'), $message);
            }
            return sprintf($this->Translate('Tibber reports an error: %s'), $message);
        }
        if (is_array($homes)) {
            return $this->Translate('The access token is valid, but Tibber returns no home for it - it probably belongs to another Tibber account.');
        }
        return $this->Translate('Unexpected answer from Tibber.');
    }

    /** Timer-Callback: Preiskurve neu abfragen (alle 20 Minuten, siehe Create()). */
    public function PriceRefresh(): void
    {
        if (!$this->PriceSourceReady()) {
            return;
        }
        $this->FetchAndCachePriceCurve();
    }

    /** Ist für den gewählten Anbieter alles da, um eine Preiskurve abzufragen (Zugangsschlüssel/Anmeldung und Zuhause/Konto)? */
    private function PriceSourceReady(): bool
    {
        if ($this->ActiveProvider() !== 'tibber') {
            return $this->ReadAttributeStringSafe('ProviderUser') !== '' && $this->EffectiveProviderAccount() !== '0';
        }
        return $this->GetPriceApiToken() !== '' && $this->EffectivePriceHomeId() !== '0';
    }

    /**
     * Timer-Callback: schaltet den aktuellen Preis exakt zum Slot-Wechsel um und plant sich auf den
     * nächsten Slot-Beginn. Arbeitet rein aus dem Cache (kein API-Aufruf) - der Preisverlauf für die
     * kommenden Stunden steht ja bereits fest.
     */
    public function PriceTick(): void
    {
        $this->ApplyCurrentPriceSlot();
        $this->ScheduleNextPriceTick();
    }

    /**
     * Schreibt den Preis des Slots, der den aktuellen Zeitpunkt abdeckt, in die Komfort-Variablen.
     * Zeitgenau, damit ein archivierter Verlauf den Preiswechsel auf die Sekunde am Slot-Beginn zeigt
     * (Voraussetzung für eine belastbare Rechnungsprüfung).
     */
    private function ApplyCurrentPriceSlot(): void
    {
        $now = time();
        foreach ($this->GetCachedPriceSlots() as $slot) {
            // Intervall [start, end) - end ist exklusiv, siehe Vertrag GetPriceCurve()
            if ($now < (int) $slot['start'] || $now >= (int) $slot['end']) {
                continue;
            }
            // Variable in €/kWh; der Cache hält ct/kWh. 4 Nachkommastellen, weil eine Rundung auf 3
            // bereits ~0,3 ct/kWh Fehler bedeuten kann - bei einer Rechnungsprüfung nicht egal.
            $this->SetValueIfExists('CurrentPrice', round(((float) $slot['price']) / 100, 4));
            // Anzeige deutsch (Verbund-Sprachregel): 1:1-Beschriftung derselben fünf Tibber-Stufen,
            // KEINE Zusammenfassung - das Einteilen bleibt Sache des EMS. Der englische Rohwert
            // bleibt im Vertrag GetPriceCurve() unter 'level_tibber' unverändert erhalten.
            $this->SetValueIfExists('CurrentPriceLevel', $this->TranslatePriceLevel((string) ($slot['level_tibber'] ?? '')));
            return;
        }
        $this->SendDebug(__FUNCTION__, 'Kein Preis-Slot deckt den aktuellen Zeitpunkt ab', 0);
    }

    /**
     * Beschriftet Tibbers Preisstufe für die Anzeige. Bewusst 1:1 (fünf Stufen bleiben fünf Stufen) -
     * eine Zusammenfassung wäre eine Bewertung, und die trifft im Verbund das EMS. Unbekannte Werte
     * werden unverändert durchgereicht, damit eine künftige neue Stufe nicht stillschweigend verschwindet.
     */
    private function TranslatePriceLevel(string $level): string
    {
        switch ($level) {
            case 'VERY_CHEAP': return $this->Translate('very cheap');
            case 'CHEAP': return $this->Translate('cheap');
            case 'NORMAL': return $this->Translate('normal');
            case 'EXPENSIVE': return $this->Translate('expensive');
            case 'VERY_EXPENSIVE': return $this->Translate('very expensive');
            default:               return $level;
        }
    }

    /** Plant PriceTick auf den nächsten Slot-Beginn (Fallback: in 5 Minuten erneut prüfen). */
    private function ScheduleNextPriceTick(): void
    {
        $now = time();
        $next = 0;
        foreach ($this->GetCachedPriceSlots() as $slot) {
            if ((int) $slot['start'] > $now) {
                $next = (int) $slot['start'];
                break; // Slots sind aufsteigend sortiert
            }
        }
        // Ohne bekannten Folge-Slot regelmäßig nachsehen; nie länger als eine Stunde warten, damit
        // sich der Takt nach einem Neustart oder einer Datenlücke von selbst wieder einfängt.
        $seconds = ($next > $now) ? ($next - $now + 1) : 300;
        $this->SetTimerInterval('PriceTick', max(5, min($seconds, 3600)) * 1000);
    }

    /**
     * Knopf im Formular: schaltet die Archivierung der Preisvariable ein (SUITE.md Punkt 19/29: Logging
     * liegt in der Hoheit des Benutzers - das Modul schaltet es nie von selbst ein, nur auf diesen Klick).
     * Schaltet bewusst NUR ein, nie aus: hat der Nutzer die Archivierung selbst gesetzt, darf der Knopf
     * sie nicht entfernen (und damit die bisherige Historie vom weiteren Mitschreiben abschneiden).
     */
    public function EnableArchiving(): string
    {
        $vid = @IPS_GetObjectIDByIdent('CurrentPrice', $this->InstanceID);
        if ($vid === false || $vid <= 0) {
            return $this->Translate('The "Current price" variable does not exist yet - enter the access token and select a home first.');
        }
        $archives = IPS_GetInstanceListByModuleID(self::ARCHIVE_MODULE);
        if (count($archives) === 0) {
            return $this->Translate('No archive control found - archiving is not possible.');
        }
        $archive = (int) $archives[0];
        if (AC_GetLoggingStatus($archive, $vid)) {
            $this->UpdateFormField('ArchiveStatus', 'caption', $this->GetArchiveStatusText());
            return $this->Translate('Archiving is already active.');
        }
        AC_SetLoggingStatus($archive, $vid, true);
        // 0 = Standard (Mittelwertbildung), NICHT Zähler: ein Preis ist ein Momentanwert, keine
        // aufsummierte Größe.
        AC_SetAggregationType($archive, $vid, 0);
        IPS_ApplyChanges($archive);
        $this->SendDebug(__FUNCTION__, 'Archivierung für "Aktueller Preis" auf Knopfdruck aktiviert (Variable ' . $vid . ')', 0);
        $this->UpdateFormField('ArchiveStatus', 'caption', $this->GetArchiveStatusText());
        return $this->Translate('✅ Archiving enabled - the price history is recorded from now on.');
    }

    /**
     * Fragt die Preiskurve (heute + morgen, sobald verfügbar) für das gewählte Preis-Zuhause ab,
     * normalisiert sie auf das Verbund-Format und schreibt sie in PriceCache. Aktualisiert außerdem
     * die Komfort-Variablen CurrentPrice/CurrentPriceLevel aus dem passenden Slot.
     *
     * Auflösung: Seit dem 1.10.2025 rechnet Tibber in Deutschland viertelstündlich ab, liefert die
     * feineren Preise aber nur, wenn man sie ausdrücklich anfordert (priceInfo(resolution:
     * QUARTER_HOURLY)). Standard "auto": zuerst viertelstündlich versuchen, bei leerem Ergebnis auf
     * stündlich zurückfallen (ältere/andere Tarife liefern nur Stundenwerte). Die Slot-Breite ergibt
     * sich ohnehin aus end-start, downstream (Timer, Vertrag) muss nichts angepasst werden.
     */
    private function FetchAndCachePriceCurve(): bool
    {
        if ($this->ActiveProvider() !== 'tibber') {
            return $this->FetchProviderPriceCurve();
        }
        $token = $this->GetPriceApiToken();
        $homeId = $this->EffectivePriceHomeId();
        if ($token === '' || $homeId === '0') {
            return false;
        }

        $pref = $this->ReadPropertyStringSafe('PriceResolution');
        $attempts = ($pref === 'hourly') ? [''] : (($pref === 'quarter') ? ['QUARTER_HOURLY'] : ['QUARTER_HOURLY', '']);

        $slots = [];
        $usedResolution = '';
        $fallback = false; // 'auto': Viertelstunden nicht bekommen, Stundenabfrage genommen
        foreach ($attempts as $resolution) {
            $priceInfo = $this->QueryPriceInfo($token, $homeId, $resolution);
            if ($priceInfo === null) {
                continue; // Abfrage fehlgeschlagen (z. B. Auflösung vom Tarif nicht unterstützt) -> nächster Versuch
            }
            $today = is_array($priceInfo['today'] ?? null) ? $priceInfo['today'] : [];
            $tomorrow = is_array($priceInfo['tomorrow'] ?? null) ? $priceInfo['tomorrow'] : [];
            $candidate = $this->NormalizePriceSlots(array_merge($today, $tomorrow));
            if (count($candidate) > 0) {
                $slots = $candidate;
                $usedResolution = ($resolution === '') ? 'stündlich' : 'viertelstündlich';
                $fallback = ($pref !== 'hourly' && $resolution === '');
                break;
            }
        }

        if (count($slots) === 0) {
            $this->SendDebug(__FUNCTION__, 'Keine Preis-Slots erhalten (alle Versuche leer/fehlgeschlagen)', 0);
            return false;
        }

        return $this->StorePriceSlots($slots, $usedResolution, $fallback);
    }

    /**
     * Legt eine frisch abgefragte Preiskurve in den Zwischenspeicher (gemeinsam für alle Anbieter): bei
     * Ausweichen von Viertelstunden auf Stunden bleiben vorhandene Viertelstunden erhalten, danach wird
     * der aktuelle Slot übernommen und der Takt auf den nächsten Slot-Wechsel gesetzt.
     *
     * @param string $usedResolution 'viertelstündlich' | 'stündlich' | '' (ohne Bedeutung, z. B. Tagespreise)
     * @param bool $fallback 'auto': Viertelstunden nicht bekommen, Stundenabfrage genommen
     */
    private function StorePriceSlots(array $slots, string $usedResolution, bool $fallback): bool
    {
        $keepCache = false;
        if ($fallback) {
            // Ein kurzer Aussetzer der Viertelstunden-Abfrage darf eine vorhandene Viertelstundenkurve
            // nicht durch Stundenwerte ersetzen (Live-Fall 08.12.2026, 00:02 Uhr).
            [$slots, $keptDays, $added] = $this->MergeHourlyFallback($slots, $this->GetCachedPriceSlots());
            if ($keptDays > 0 && !$this->ReadAttributeBooleanSafe('PriceFallbackActive')) {
                $this->LogMessage(sprintf($this->Translate('Quarter-hourly prices could not be loaded from %s - existing quarter-hourly values are kept, hourly values only fill days without data. It is tried again at the next fetch.'), $this->ProviderName()), KL_WARNING);
                $this->WriteAttributeBoolean('PriceFallbackActive', true);
            }
            $keepCache = !$added; // nichts Neues: Cache samt Abrufzeitpunkt unverändert lassen
        } elseif ($usedResolution === 'viertelstündlich' && $this->ReadAttributeBooleanSafe('PriceFallbackActive')) {
            $this->LogMessage($this->Translate('Quarter-hourly prices are available again.'), KL_MESSAGE);
            $this->WriteAttributeBoolean('PriceFallbackActive', false);
        }

        if ($keepCache) {
            $this->SendDebug(__FUNCTION__, 'Viertelstundenpreise fehlen - vorhandene Kurve bleibt unverändert', 0);
        } else {
            $this->WriteAttributeString('PriceCache', json_encode(['fetchedAt' => time(), 'slots' => $slots]));
            $this->SendDebug(__FUNCTION__, count($slots) . ' Preis-Slots zwischengespeichert (' . $usedResolution . ')', 0);
        }

        // Aktuellen Slot sofort übernehmen und den Takt auf den nächsten Slot-Wechsel setzen.
        $this->ApplyCurrentPriceSlot();
        $this->ScheduleNextPriceTick();
        return true;
    }

    /**
     * Mischt die stündliche Ausweichantwort mit der vorhandenen Kurve, tageweise: Ein Tag ab heute, für
     * den der Cache schon Viertelstunden hat, behält diese; Stundenwerte füllen nur Tage ohne
     * Viertelstunden. Zurückliegende Tage des Caches werden verworfen.
     *
     * @return array{0:array,1:int,2:bool} [Slots aufsteigend, Anzahl behaltener Tage, kam etwas Neues dazu]
     */
    private function MergeHourlyFallback(array $hourly, array $cached): array
    {
        $today = date('Y-m-d');
        $quarterDays = [];
        foreach ($cached as $slot) {
            $day = date('Y-m-d', (int) $slot['start']);
            if ($day >= $today && ((int) $slot['end'] - (int) $slot['start']) < 3600) {
                $quarterDays[$day] = true;
            }
        }

        $merged = array_values(array_filter($cached, fn ($s) => isset($quarterDays[date('Y-m-d', (int) $s['start'])])));
        $known = [];
        foreach ($cached as $slot) {
            $known[date('Y-m-d', (int) $slot['start'])] = true;
        }
        $added = false;
        foreach ($hourly as $slot) {
            $day = date('Y-m-d', (int) $slot['start']);
            if (isset($quarterDays[$day])) {
                continue;
            }
            $merged[] = $slot;
            $added = $added || !isset($known[$day]);
        }
        usort($merged, fn ($a, $b) => (int) $a['start'] <=> (int) $b['start']);
        // Ohne jede Viertelstunde im Cache (z. B. reiner Stundentarif) gilt die Antwort wie bisher als neu.
        return [$merged, count($quarterDays), $added || count($quarterDays) === 0];
    }

    /**
     * Führt eine einzelne priceInfo-Abfrage aus. $resolution = '' -> ohne Auflösungsangabe (Tibbers
     * Standard, aktuell stündlich); 'QUARTER_HOURLY' -> viertelstündlich. Bewusst ohne das
     * "current"-Feld: der aktuelle Preis wird aus den Slots abgeleitet (PriceTick), damit Variable
     * und Vertrag garantiert dieselbe Quelle haben. Rückgabe: priceInfo-Array oder null bei Fehler.
     */
    private function QueryPriceInfo(string $token, string $homeId, string $resolution): ?array
    {
        $arg = ($resolution !== '') ? ('(resolution: ' . $resolution . ')') : '';
        // energy/tax zusätzlich holen: Tibbers eigene Zweiteilung (total = energy + tax) dient in der
        // Rechnungsprüfung als unabhängiger Kreuzprobe-Anker (siehe GetPriceCurve/tibberEnergy/-Tax).
        $query = '{ viewer { home(id: "' . $homeId . '") { currentSubscription { priceInfo' . $arg . ' {'
            . ' today { total energy tax startsAt level }'
            . ' tomorrow { total energy tax startsAt level }'
            . ' } } } } }';
        $result = $this->HttpPost(self::PRICE_GQL_URL, json_encode(['query' => $query]), true, $token);
        if ($result === null || isset($result['errors'])) {
            $this->SendDebug(__FUNCTION__, 'Preisabfrage (' . ($resolution ?: 'Standard') . ') fehlgeschlagen: '
                . json_encode($result['errors'] ?? 'keine Antwort'), 0);
            return null;
        }
        $priceInfo = $result['data']['viewer']['home']['currentSubscription']['priceInfo'] ?? null;
        return is_array($priceInfo) ? $priceInfo : null;
    }

    /**
     * Wandelt die rohen Tibber-Preis-Slots (startsAt/total/level je Slot) in das Verbund-Format um:
     * [{start,end,price,basis,netzentgelt,level,level_tibber}]. "end" wird aus dem Abstand zum
     * jeweils nächsten Slot berechnet (Tibber liefert je nach Tarif Stunden- oder Viertelstunden-
     * Werte, exklusiv: end eines Slots = start des nächsten); der letzte Slot übernimmt die Dauer
     * des vorherigen (Fallback 3600 s, falls nur ein Slot vorliegt). Fehlende/ungültige Rohdaten
     * werden übersprungen statt erfunden - Lücken in der zurückgegebenen Liste sind zulässig.
     */
    private function NormalizePriceSlots(array $rawSlots): array
    {
        $starts = [];
        foreach ($rawSlots as $s) {
            if (!is_array($s) || !isset($s['startsAt'])) {
                continue;
            }
            $starts[] = strtotime((string) $s['startsAt']);
        }

        $out = [];
        $lastDuration = 3600;
        foreach ($rawSlots as $i => $s) {
            if (!is_array($s) || !isset($s['startsAt'], $s['total'])) {
                continue;
            }
            $start = strtotime((string) $s['startsAt']);
            $duration = isset($starts[$i + 1]) ? ($starts[$i + 1] - $start) : $lastDuration;
            if ($duration > 0) {
                $lastDuration = $duration;
            }
            $tibberLevel = (string) ($s['level'] ?? '');
            $out[] = [
                'start'        => $start,
                'end'          => $start + $duration,
                'price'        => round(((float) $s['total']) * 100, 2),
                'basis'        => 'endkunde',
                'netzentgelt'  => 'enthalten',
                // Einstufung ist Sache des EMS (Steuerhoheits-Regel: Entscheidungen gehören dorthin,
                // nicht in die Signalquelle) - hier bewusst IMMER null, um keine zweite, abweichende
                // Taxonomie neben der des EMS zu erzeugen. Tibbers eigenes (5-stufiges) Vokabular
                // bleibt separat in level_tibber erhalten, unverändert und unübersetzt.
                'level'        => null,
                'level_tibber' => $tibberLevel !== '' ? $tibberLevel : null,
                // Tibbers eigene Zweiteilung (roh, ct/kWh) als Kreuzprobe-Anker für die
                // Rechnungsprüfung - null, wenn die API sie für diesen Slot nicht liefert.
                'tibberEnergy' => isset($s['energy']) ? round(((float) $s['energy']) * 100, 4) : null,
                'tibberTax'    => isset($s['tax']) ? round(((float) $s['tax']) * 100, 4) : null,
            ];
        }
        return $out;
    }

    /**
     * Öffentlicher Vertrag für preisgetriebene Automationen/EMS: Endkunden-Preiskurve (heute + morgen,
     * sobald von Tibber veröffentlicht) als Liste von Zeit-Slots, aufsteigend nach 'start'. Konvention
     * wie MHUB_GetFunctions (Liste statt Einzelobjekt, auch bei leerem/einzelnem Ergebnis).
     *
     * Rückgabe je Slot: ['start'=>int Unix (inklusiv), 'end'=>int Unix (EXKLUSIV, Intervall
     * [start,end)), 'price'=>float ct/kWh brutto inkl. USt., 'basis'=>'endkunde',
     * 'netzentgelt'=>'enthalten', 'level'=>null, 'level_tibber'=>string|null].
     *
     * Je Slot zusätzlich 'contractVersion'=>string ("Major.Minor", Verbund-Konvention) - bewusst je
     * Slot statt als Top-Level-Feld, weil die Rückgabe eine Liste ist (Top-Level bräche die Iteration).
     *
     * Ist im Formular „Tarif & Netzentgelt" aktiviert, kommen zusätzlich (Rechnungsprüfung):
     * 'components'=>['spot','beschaffung','netzentgelt','steuernAbgaben'] (alle ct/kWh NETTO),
     * 'vat'=>float (%), 'tibberEnergy'/'tibberTax'=>float|null (Tibbers eigene Zweiteilung als
     * unabhängiger Kreuzprobe-Anker). 'components' ist eine REKONSTRUKTION aus der Konfiguration;
     * 'price' bleibt Tibbers autoritative Zahl. Weichen sie ab, ist das ein Prüfbefund, kein Bug
     * (gleiche Trennung wie bei 'level'). 'spot' wird als Rest gebildet (price_netto minus alle
     * bekannten Aufschläge), damit die Summe der components exakt price_netto ergibt; 'spot' kann
     * dabei NEGATIV sein (echte negative Börsenpreise, z. B. zur Solar-Mittagsspitze) - das ist kein
     * Fehler. Kreuzprobe: 'spot' deckt sich empirisch fast genau mit Tibbers 'tibberEnergy'.
     *
     * 'basis'/'netzentgelt' sind konstant, weil dieses Modul ausschließlich den vollständigen
     * Tibber-Endkundenpreis liefert (inkl. evtl. zeitvariabler Netzentgelte wie §14a Modul 3) -
     * nie einen reinen Spotpreis. 'level' ist bewusst IMMER null (Einstufung trifft das EMS
     * einheitlich für alle Quellen, siehe CLAUDE.md) - NICHT durchreichen, sonst entsteht dieselbe
     * Preislage mit zwei unterschiedlichen Einstufungen. Lücken in der Liste sind zulässig, Aufrufer
     * dürfen keine lückenlose Abdeckung annehmen. Ist der Cache leer (frisch angelegte Instanz, noch
     * kein Timer gelaufen), wird einmalig synchron nachgeladen, damit der erste Aufruf nicht leer
     * zurückkommt.
     */
    public function GetPriceCurve(): array
    {
        // Demo-Override (siehe SetDemoPriceCurve()): NUR aktiv, wenn das Property explizit gesetzt
        // ist - die produktive Instanz hat es nie an, kein Risiko einer versehentlichen Vermischung.
        if ($this->ReadPropertyBooleanSafe('DemoOverrideEnabled')) {
            $demo = json_decode($this->ReadAttributeStringSafe('DemoPriceCurve'), true);
            if (!is_array($demo)) {
                return [];
            }
            foreach ($demo as &$slot) {
                $slot['contractVersion'] = $slot['contractVersion'] ?? self::CONTRACT_PRICECURVE;
                $slot['contractType'] = self::CONTRACT_TYPE_PRICE;
            }
            unset($slot);
            return $demo;
        }

        if (!$this->PriceSourceReady()) {
            return [];
        }
        $cache = json_decode($this->ReadAttributeStringSafe('PriceCache'), true);
        if (!is_array($cache) || (int) ($cache['fetchedAt'] ?? 0) === 0) {
            // Nachladen bewusst gedrosselt: Der Zeitstempel im Cache wird nur bei ERFOLG gesetzt.
            // Ohne Drossel würde bei dauerhaft scheiterndem Abruf (Netz weg, Schlüssel ungültig,
            // Störung bei Tibber) jeder Aufruf eine neue synchrone HTTP-Anfrage mit 30 s Zeitlimit
            // auslösen - und diese Funktion wird von mehreren Modulen aus der Visualisierung heraus
            // aufgerufen. Deshalb den VERSUCH festhalten, nicht nur den Erfolg.
            $lastTry = $this->ReadAttributeIntegerSafe('PriceLastTry');
            if (time() - $lastTry >= self::PRICE_RETRY_SECONDS) {
                $this->WriteAttributeInteger('PriceLastTry', time());
                $this->FetchAndCachePriceCurve();
            } else {
                $this->SendDebug(__FUNCTION__, 'Nachladen übersprungen (letzter Versuch vor '
                    . (time() - $lastTry) . ' s gescheitert)', 0);
            }
        }

        $slots = $this->GetCachedPriceSlots();
        // Abrufzeitpunkt der Kurve (Unix) als Frischemarke je Slot; nach einem eventuellen Nachladen
        // oben frisch aus dem Cache gelesen. Fehlt er (0), bleibt das optionale Feld weg.
        $cacheNow = json_decode($this->ReadAttributeStringSafe('PriceCache'), true);
        $updatedAt = is_array($cacheNow) ? (int) ($cacheNow['fetchedAt'] ?? 0) : 0;
        // Tarifzerlegung (§14a, Netzentgelte) gibt es nur für Tibber; die Werte im Formular sind Tibber-Tarifwerte
        $tariff = $this->ActiveProvider() === 'tibber' && $this->ReadPropertyBooleanSafe('TariffEnabled');
        $provider = $this->ActiveProvider();
        // contractVersion additiv JE SLOT (nicht als Top-Level-Feld): GetPriceCurve liefert eine
        // Liste, ein Top-Level-Schlüssel bräche die Iteration der Konsumenten. Auf leerer Liste fehlt
        // die Version - ein Konsument liest sie aus einem beliebigen Slot (oder aus GetTariffConfig).
        // Zusätzlich (nur wenn Tarifzerlegung aktiv) die components/vat je Slot. Bewusst zur
        // Abfragezeit, nicht im Cache: geänderte Netz-Config bzw. Version wirkt sofort.
        foreach ($slots as &$slot) {
            $slot['contractVersion'] = self::CONTRACT_PRICECURVE;
            $slot['contractType'] = self::CONTRACT_TYPE_PRICE;
            $slot['provider'] = $provider;
            // Energieanteil netto (ct/kWh, ohne Mehrwertsteuer), anbieterneutral. Fehlt er, bleibt das Feld weg
            // (nie 0): bei Tibber ist es dasselbe wie tibberEnergy, auch für Slots aus älterem Zwischenspeicher.
            if (!isset($slot['energyNet']) && isset($slot['tibberEnergy']) && $slot['tibberEnergy'] !== null) {
                $slot['energyNet'] = $slot['tibberEnergy'];
            }
            if (!isset($slot['vat'])) {
                $slot['vat'] = self::VAT_PERCENT;
            }
            if ($updatedAt > 0) {
                $slot['updatedAt'] = $updatedAt;
            }
            if ($tariff) {
                $slot['components'] = $this->ComputePriceComponents($slot);
                $slot['vat'] = self::VAT_PERCENT;
            }
        }
        unset($slot);
        return $slots;
    }

    /**
     * Öffentlicher Vertrag (Dashboard-Anfrage, 01.09.2026, für die NRG-Stack-Demo auf
     * demo.gureth.eu): setzt eine manuelle Preiskurve, die GetPriceCurve() zurückgibt, SOLANGE
     * `DemoOverrideEnabled` im Formular aktiviert ist. Ohne dieses Property bleibt die Funktion
     * wirkungslos (schreibt zwar das Attribut, GetPriceCurve() liest es aber nur bei aktivem
     * Override) - so kann ein versehentlicher Aufruf auf der produktiven Instanz keine echten Daten
     * überschreiben, solange dort niemand aktiv den Demo-Modus einschaltet.
     *
     * $Json muss dieselbe Slot-Form wie GetPriceCurve() haben (mindestens 'start'=>int Unix,
     * 'price'=>float ct/kWh je Eintrag) - 'contractVersion' wird automatisch ergänzt, falls es fehlt.
     * Bewusst als rohes JSON statt eines PHP-Arrays: einfacher aus einem Fremdmodul heraus per
     * `json_encode()` aufzurufen, ohne IPS-Typkonvertierung für verschachtelte Arrays zu riskieren.
     *
     * @return array ['success'=>bool, 'error'=>string|null, 'slotCount'=>int]
     */
    public function SetDemoPriceCurve(string $Json): array
    {
        if (!$this->ReadPropertyBooleanSafe('DemoOverrideEnabled')) {
            return ['success' => false, 'error' => $this->Translate('Demo override is not enabled (property "DemoOverrideEnabled" in the form).'), 'slotCount' => 0];
        }
        $decoded = json_decode($Json, true);
        if (!is_array($decoded)) {
            return ['success' => false, 'error' => $this->Translate('Invalid JSON.'), 'slotCount' => 0];
        }
        foreach ($decoded as $slot) {
            if (!is_array($slot) || !isset($slot['start'], $slot['price'])) {
                return ['success' => false, 'error' => $this->Translate('Every slot needs at least "start" (Unix timestamp) and "price" (ct/kWh).'), 'slotCount' => 0];
            }
        }
        $this->WriteAttributeString('DemoPriceCurve', json_encode($decoded));
        return ['success' => true, 'error' => null, 'slotCount' => count($decoded)];
    }

    /**
     * Öffentlicher Vertrag (Ergänzung zu GetPriceCurve): die FIXEN, NICHT per-kWh anfallenden Positionen
     * für die Monats-Endabrechnung, die ein Konsument (EMS) mit der gemessenen Slot-Energie zusammenführt.
     * Bewusst als Getter statt Direktzugriff auf unsere Property-Namen – die bleiben so intern.
     *
     * Jahresbeträge zusätzlich als /365-Tageswert (netzGrundpreisDay, paragraph14aReductionDay), weil
     * mehrere Netz-Positionen im Preisblatt als €/a veröffentlicht und erst auf den Tag heruntergerechnet
     * werden. Die "Netzentgelt nicht < 0"-Nebenbedingung der §14a-Reduzierung wendet der KONSUMENT an
     * (sie hängt vom tatsächlichen Netzentgelt des Abrechnungstags ab, das wir hier nicht kennen).
     * Alle €-Werte brutto? Nein – Grundpreise/Reduzierung wie im Preisblatt (netto); vat separat.
     */
    public function GetTariffConfig(): array
    {
        // Andere Anbieter als Tibber: Die fixen Positionen (Netz-Grundpreis, §14a, Tibber-Grundgebühr, Aktionen)
        // sind Tibber-Tarifwerte aus dem Formular und gelten dort nicht - nichts davon als fremde Werte ausgeben.
        if ($this->ActiveProvider() !== 'tibber') {
            return [
                'contractVersion'           => self::CONTRACT_TARIFFCONFIG,
                'contractType'              => self::CONTRACT_TYPE_TARIFF,
                'provider'                  => $this->ActiveProvider(),
                'active'                    => false,
                'vat'                       => self::VAT_PERCENT,
                'taxStand'                  => self::TAX_STAND,
                'netzGrundpreisYear'        => 0.0,
                'netzGrundpreisDay'         => 0.0,
                'paragraph14aEnabled'       => false,
                'paragraph14aReductionYear' => 0.0,
                'paragraph14aReductionDay'  => 0.0,
                'tibberBaseFeeMonth'        => 0.0,
                'campaigns'                 => [],
            ];
        }
        return [
            'contractVersion'           => self::CONTRACT_TARIFFCONFIG,
            'contractType'              => self::CONTRACT_TYPE_TARIFF,
            'provider'                  => 'tibber',
            'active'                    => $this->ReadPropertyBooleanSafe('TariffEnabled'),
            'vat'                       => self::VAT_PERCENT,
            'taxStand'                  => self::TAX_STAND,
            // fixe Positionen (nicht per kWh) für die Monatsrechnung:
            'netzGrundpreisYear'        => $this->ReadPropertyFloatSafe('NetzGrundpreisYear'),
            'netzGrundpreisDay'         => round($this->ReadPropertyFloatSafe('NetzGrundpreisYear') / 365, 6),
            'paragraph14aEnabled'       => $this->ReadPropertyBooleanSafe('Paragraph14aEnabled'),
            'paragraph14aReductionYear' => $this->ReadPropertyFloatSafe('Paragraph14aReductionYear'),
            'paragraph14aReductionDay'  => round($this->ReadPropertyFloatSafe('Paragraph14aReductionYear') / 365, 6),
            'tibberBaseFeeMonth'        => $this->ReadPropertyFloatSafe('TibberBaseFeeMonth'),
            'campaigns'                 => $this->BuildCampaigns(),
        ];
    }

    /**
     * Öffentlicher Vertrag (EMS-abgestimmt, 27.08.2026): zerlegt einen EINZELNEN, von außen
     * übergebenen Preis (z. B. aus einer historischen Quelle wie einem Drittmodul, das eigene
     * Preis-Historie archiviert - wir selbst archivieren aktuell keine historischen Preise) in
     * dieselben Komponenten wie GetPriceCurve() (spot/beschaffung/netzentgelt/steuernAbgaben).
     *
     * WICHTIG, unbedingt beachten: Die Zerlegung nutzt IMMER das AKTUELL im Formular hinterlegte
     * Tarif-Config (Netzentgelte, §14a, Beschaffungskosten) - für einen $Timestamp in der
     * Vergangenheit ist das nur korrekt, wenn sich diese Werte seither nicht geändert haben. Wir
     * führen keine Versionshistorie des Tarif-Configs; eine rückwirkend korrekte Zerlegung über
     * einen Tarifwechsel hinweg ist damit nicht möglich - das ist eine bewusste Näherung, kein
     * Versehen.
     *
     * @return array ['contractVersion'=>'1.0', 'success'=>bool, 'error'=>string|null,
     *                'start'=>int, 'price'=>float, 'vat'=>float|null,
     *                'components'=>array{spot,beschaffung,netzentgelt,steuernAbgaben}|null]
     */
    public function DecomposePrice(float $PriceCtPerKwh, int $Timestamp): array
    {
        if ($this->ActiveProvider() !== 'tibber') {
            return [
                'contractVersion' => self::CONTRACT_DECOMPOSEPRICE,
                'success'         => false,
                'error'           => $this->Translate('Price breakdown is only available for Tibber.'),
                'start'           => $Timestamp,
                'price'           => $PriceCtPerKwh,
                'vat'             => null,
                'components'      => null,
            ];
        }
        if (!$this->ReadPropertyBooleanSafe('TariffEnabled')) {
            return [
                'contractVersion' => self::CONTRACT_DECOMPOSEPRICE,
                'success'         => false,
                'error'           => $this->Translate('Price breakdown is not enabled (panel “Tariff & grid fees”).'),
                'start'           => $Timestamp,
                'price'           => $PriceCtPerKwh,
                'vat'             => null,
                'components'      => null,
            ];
        }

        return [
            'contractVersion' => self::CONTRACT_DECOMPOSEPRICE,
            'success'         => true,
            'error'           => null,
            'start'           => $Timestamp,
            'price'           => $PriceCtPerKwh,
            'vat'             => self::VAT_PERCENT,
            'components'      => $this->ComputePriceComponents(['price' => $PriceCtPerKwh, 'start' => $Timestamp]),
        ];
    }

    /**
     * Befristete Rabatte/Kampagnen für die Monatsrechnung. Datumsgrenzen als Unix-Zeitstempel wie
     * bei GetPriceCurve (start/end): validFrom = 00:00:00 des Von-Tages (inklusiv), validUntil =
     * 23:59:59 des Bis-Tages (inklusiv, „gültig bis <Datum>" schließt den Tag ein), 0 = unbefristet.
     * amountMonth ist signiert (negativ = Rabatt). Der Konsument wendet nur die im Abrechnungszeitraum
     * aktiven an.
     */
    private function BuildCampaigns(): array
    {
        $raw = json_decode($this->ReadPropertyStringSafe('TariffCampaigns'), true);
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $c) {
            if (!is_array($c)) {
                continue;
            }
            $from = trim((string) ($c['ValidFrom'] ?? ''));
            $until = trim((string) ($c['ValidUntil'] ?? ''));
            $fromTs = ($from !== '') ? strtotime($from . ' 00:00:00') : 0;
            $untilTs = ($until !== '') ? strtotime($until . ' 23:59:59') : 0;
            $out[] = [
                'label'       => (string) ($c['Label'] ?? ''),
                'amountMonth' => round((float) ($c['AmountMonth'] ?? 0), 2),
                'validFrom'   => is_int($fromTs) ? $fromTs : 0,
                'validUntil'  => is_int($untilTs) ? $untilTs : 0,
            ];
        }
        return $out;
    }

    /**
     * Zerlegt den (brutto) Slot-Preis in die vier Netto-Bestandteile für die Rechnungsprüfung.
     * netzentgelt und steuernAbgaben sind aus der Config bekannt, spot wird als Rest gebildet, damit
     * die Summe exakt dem Netto-Preis entspricht. Alle Rückgabewerte ct/kWh netto.
     */
    private function ComputePriceComponents(array $slot): array
    {
        $vatFactor = 1 + self::VAT_PERCENT / 100;
        $priceNet = ((float) $slot['price']) / $vatFactor; // price ist brutto ct/kWh
        $beschaffung = $this->ReadPropertyFloatSafe('PriceBeschaffung');
        $netzentgelt = $this->NetzentgeltForSlot((int) $slot['start']);
        $steuernAbgaben = $this->ReadPropertyFloatSafe('PriceKonzession')
            + self::TAX_STROMSTEUER + self::TAX_OFFSHORE + self::TAX_KWK + self::TAX_STROMNEV19;
        $spot = $priceNet - $beschaffung - $netzentgelt - $steuernAbgaben;

        return [
            'spot'           => round($spot, 4),
            'beschaffung'    => round($beschaffung, 4),
            'netzentgelt'    => round($netzentgelt, 4),
            'steuernAbgaben' => round($steuernAbgaben, 4),
        ];
    }

    /**
     * Netzentgelt (ct/kWh netto) für den Zeitpunkt eines Slots: §14a-Modul-3-Zeittarif (HT/ST/NT)
     * anhand der Zeitfenster, ODER der normale Arbeitspreis, wenn Modul 3 im betreffenden Quartal
     * nicht gilt. Fällt der Zeitpunkt in kein Fenster (lückenhafte Config), gilt der Arbeitspreis.
     */
    private function NetzentgeltForSlot(int $start): float
    {
        $quarter = (int) ceil((int) date('n', $start) / 3);
        if (!$this->ReadPropertyBooleanSafe('Modul3Q' . $quarter)) {
            return $this->ReadPropertyFloatSafe('NetzArbeitspreis');
        }
        $band = $this->BandForTime((int) date('G', $start) * 60 + (int) date('i', $start));
        switch ($band) {
            case 'HT': return $this->ReadPropertyFloatSafe('NetzHT');
            case 'NT': return $this->ReadPropertyFloatSafe('NetzNT');
            case 'ST': return $this->ReadPropertyFloatSafe('NetzST');
            default:   return $this->ReadPropertyFloatSafe('NetzArbeitspreis'); // kein Fenster trifft
        }
    }

    /**
     * Bestimmt die Tarifstufe (HT/ST/NT) für eine Uhrzeit (Minuten seit Mitternacht) anhand der
     * konfigurierten Zeitfenster. Fenster über Mitternacht (From > To bzw. To = 00:00) werden
     * korrekt behandelt. Rückgabe '' , wenn kein Fenster passt.
     */
    private function BandForTime(int $minuteOfDay): string
    {
        $windows = json_decode($this->ReadPropertyStringSafe('NetzWindows'), true);
        if (!is_array($windows)) {
            return '';
        }
        foreach ($windows as $w) {
            if (!is_array($w)) {
                continue;
            }
            $from = $this->TimeToMinutes((string) ($w['From'] ?? ''));
            $to = $this->TimeToMinutes((string) ($w['To'] ?? ''));
            if ($from === null || $to === null) {
                continue;
            }
            if ($to === 0) {
                $to = 1440; // "00:00" als Bis meint Tagesende
            }
            $hit = ($from <= $to)
                ? ($minuteOfDay >= $from && $minuteOfDay < $to)          // normales Fenster
                : ($minuteOfDay >= $from || $minuteOfDay < $to);        // Fenster über Mitternacht
            if ($hit) {
                return (string) ($w['Band'] ?? '');
            }
        }
        return '';
    }

    /** "HH:MM" -> Minuten seit Mitternacht (0..1440), oder null bei ungültigem Format. */
    private function TimeToMinutes(string $hhmm): ?int
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($hhmm), $m)) {
            return null;
        }
        $min = (int) $m[1] * 60 + (int) $m[2];
        return ($min >= 0 && $min <= 1440) ? $min : null;
    }

    /** Zwischengespeicherte Preis-Slots (ohne Nachladen) - gemeinsame Basis für Timer und Vertrag. */
    private function GetCachedPriceSlots(): array
    {
        $cache = json_decode($this->ReadAttributeStringSafe('PriceCache'), true);
        return is_array($cache['slots'] ?? null) ? $cache['slots'] : [];
    }

    // ---------------------------------------------------------------------
    // WebSocket-Parent-Konfiguration & Handshake
    // ---------------------------------------------------------------------

    public function GetConfigurationForParent()
    {
        $headers = [
            ['Name' => 'Authorization', 'Value' => 'Bearer ' . $this->ReadAttributeStringSafe('JWT')],
            ['Name' => 'Sec-WebSocket-Protocol', 'Value' => 'graphql-transport-ws'],
            ['Name' => 'User-Agent', 'Value' => 'Symcon-TibberGridReward/1.0'],
        ];
        $config = [
            'Active'            => $this->GridRewardsEnabled(),
            'URL'               => self::WS_URL,
            'VerifyCertificate' => true,
            'Headers'           => json_encode($headers),
        ];
        return json_encode($config);
    }

    private function UpdateConfigurationForParent(): void
    {
        $parentId = (int) @IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($parentId <= 0) {
            $this->SendDebug(__FUNCTION__, 'Kein Parent-I/O vorhanden', 0);
            return;
        }
        $script = 'IPS_SetConfiguration(' . $parentId . ', \'' . $this->GetConfigurationForParent() . '\');' . PHP_EOL;
        $script .= 'IPS_ApplyChanges(' . $parentId . ');';
        IPS_RunScriptText($script); // triggert IM_CHANGESTATUS im MessageSink
    }

    private function RegisterMessageParent(): int
    {
        $ioId = (int) @IPS_GetInstance($this->InstanceID)['ConnectionID'];
        $prev = $this->ReadAttributeIntegerSafe('Parent_IO');
        if ($ioId !== $prev) {
            if ($prev !== 0) {
                $this->UnregisterMessage($prev, IM_CHANGESTATUS);
            }
            $this->WriteAttributeInteger('Parent_IO', $ioId);
        }
        if ($ioId !== 0) {
            $this->RegisterMessage($ioId, IM_CHANGESTATUS);
        }
        return $ioId;
    }

    private function StartAuthorization(): void
    {
        if (!$this->GridRewardsEnabled()) {
            return;
        }
        // Auth läuft über den Authorization-Header → connection_init ohne Payload
        $this->SendToWS(json_encode(['type' => 'connection_init']));
        $this->SendDebug(__FUNCTION__, 'connection_init gesendet', 0);
        // Wächter nicht erst an der ersten 'next'-Nachricht festmachen: kommt nach dem Verbindungsaufbau
        // gar nichts an, soll trotzdem neu verbunden werden. Jede 'next' setzt ihn auf 60 s.
        $this->SetTimerInterval('StartWatchdog', self::WATCHDOG_CONNECT_MS);
    }

    private function SubscribeData(): void
    {
        $query = 'subscription gridRewardsSubscription($homeId: String!) {'
            . ' gridRewardStatus(homeId: $homeId) {'
            . ' homeId'
            . ' state { __typename ... on GridRewardAvailable { kind } ... on GridRewardUnavailable { reasons } ... on GridRewardDelivering { reason } }'
            . ' rewardCurrency rewardCurrentMonth rewardAllTime'
            . ' flexDevices {'
            . ' __typename'
            . ' ... on GridRewardVehicle { kind vehicleId shortName make isPluggedIn isSmartChargingEnabled state { __typename ... on GridRewardAvailable { kind } ... on GridRewardUnavailable { reasons } ... on GridRewardDelivering { reason } } }'
            . ' ... on GridRewardBattery { kind batteryId shortName make isSmartModeEnabled state { __typename ... on GridRewardAvailable { kind } ... on GridRewardUnavailable { reasons } ... on GridRewardDelivering { reason } } }'
            . ' } } }';

        $frame = [
            'id'      => (string) $this->ReadPropertyIntegerSafe('SubID'),
            'type'    => 'subscribe',
            'payload' => [
                'operationName' => 'gridRewardsSubscription',
                'variables'     => ['homeId' => $this->ReadPropertyStringSafe('Home_ID')],
                'query'         => $query,
            ],
        ];
        $this->SendToWS(json_encode($frame));
        $this->SendDebug(__FUNCTION__, 'Subscribe gesendet für Home ' . $this->ReadPropertyStringSafe('Home_ID'), 0);
    }

    private function SendToWS(string $payload): void
    {
        $data = json_encode(['DataID' => self::WS_DATA_ID, 'Buffer' => $payload]);
        $this->SendDebug(__FUNCTION__, $payload, 0);
        @$this->SendDataToParent($data);
    }

    /**
     * Simuliert einen Grid-Reward-Status zu Testzwecken – durchläuft exakt denselben Code wie ein
     * echtes Tibber-Ereignis (Modusbestimmung, Energiezählung, Einsatz-Log und die konfigurierten
     * EMS-Aktionen). So kann jeder seine EMS-Verdrahtung testen, ohne auf einen echten, seltenen
     * Einsatz zu warten. ACHTUNG: löst dabei wirklich die im Formular hinterlegten RequestAction-
     * Befehle an die konfigurierten Zielvariablen aus.
     *
     * @param string $reason 'available' (kein Einsatz), 'excess' (Laden) oder 'shortage' (Drosselung)
     */
    public function Simulate(string $reason): void
    {
        $state = ($reason === 'excess' || $reason === 'shortage')
            ? ['__typename' => 'GridRewardDelivering', 'reason' => $reason]
            : ['__typename' => 'GridRewardAvailable', 'kind' => 'available'];

        // Echte Flex-Geräte-Liste aus dem letzten realen Status übernehmen, statt sie zu leeren.
        $cached = json_decode($this->ReadAttributeStringSafe('LastRealStatus'), true);
        $flexDevices = is_array($cached['flexDevices'] ?? null) ? $cached['flexDevices'] : [];

        $this->SendDebug(__FUNCTION__, 'Simuliere Status: ' . $reason, 0);
        $this->ProcessGridReward([
            'state'              => $state,
            'rewardCurrency'     => (string) $this->GetValueSafe('Currency'),
            'rewardCurrentMonth' => (float) $this->GetValueSafe('RewardCurrentMonth'),
            'rewardAllTime'      => (float) $this->GetValueSafe('RewardAllTime'),
            'flexDevices'        => $flexDevices,
        ]);
    }

    /**
     * Beendet die Simulation: zeigt sofort den zuletzt zwischengespeicherten echten Status als
     * Näherung (kein Warten), fordert aber zusätzlich einen FRISCHEN Status direkt von Tibber an
     * (erneutes Ab-/Anmelden der laufenden Subscription). Der frische Push kommt als normales
     * "next"-Paket herein und überschreibt die Näherung automatisch, falls sich der echte Status
     * inzwischen geändert haben sollte – zuverlässiger als sich allein auf den Cache zu verlassen.
     */
    public function ResetSimulation(): void
    {
        $cached = json_decode($this->ReadAttributeStringSafe('LastRealStatus'), true);
        if (is_array($cached)) {
            $this->SendDebug(__FUNCTION__, 'Zeige zwischengespeicherten Status, fordere frischen Push an', 0);
            $this->ProcessGridReward($cached);
        } else {
            $this->SendDebug(__FUNCTION__, 'Noch kein echter Status bekannt, fordere frischen Push an', 0);
        }

        // Laufende Subscription sauber beenden und neu abonnieren -> Tibber schickt umgehend den
        // aktuellen Status als frisches "next".
        $this->SendToWS(json_encode(['id' => (string) $this->ReadPropertyIntegerSafe('SubID'), 'type' => 'complete']));
        $this->SubscribeData();
    }

    // ---------------------------------------------------------------------
    // Verarbeitung des Grid-Reward-Status
    // ---------------------------------------------------------------------

    private function ProcessGridReward(array $status): void
    {
        $state = $status['state'] ?? [];
        [$stateName, $stateReason, $delivering] = $this->ParseState($state);

        $this->SetValueIfExists('Delivering', $delivering);
        $this->SetValueIfExists('State', $stateName);
        $this->SetValueIfExists('StateReason', $stateReason);
        $this->SetValueIfExists('Currency', (string) ($status['rewardCurrency'] ?? ''));
        $this->SetValueIfExists('RewardCurrentMonth', (float) ($status['rewardCurrentMonth'] ?? 0));
        $this->SetValueIfExists('RewardAllTime', (float) ($status['rewardAllTime'] ?? 0));

        $devices = $status['flexDevices'] ?? [];
        $this->SetValueIfExists('FlexDeviceCount', count($devices));
        $this->SetValueIfExists('FlexDevices', $this->FormatFlexDevices($devices));
        $this->UpdateFlexDeviceSince(is_array($devices) ? $devices : []);

        // Modus (nutzt Delivering/StateReason + Ladezustand), Event-Flanken, Sollwert + KPI
        $this->SumWallboxes();
        $this->UpdateKPI();

        $this->SendDebug(__FUNCTION__, 'State=' . $stateName . ' Delivering=' . ($delivering ? '1' : '0') . ' Reason=' . $stateReason, 0);
    }

    /**
     * @return array{0:string,1:string,2:bool} [Anzeige-Status, Begründung, Delivering-Flag]
     */
    private function ParseState(array $state): array
    {
        $typename = $state['__typename'] ?? '';
        switch ($typename) {
            case 'GridRewardDelivering':
                return [$this->Translate('Delivering'), (string) ($state['reason'] ?? ''), true];
            case 'GridRewardAvailable':
                return [$this->Translate('Available'), (string) ($state['kind'] ?? ''), false];
            case 'GridRewardUnavailable':
                $reasons = $state['reasons'] ?? [];
                return [$this->Translate('Unavailable'), is_array($reasons) ? implode(', ', $reasons) : (string) $reasons, false];
            default:
                return [$this->Translate('Unknown'), '', false];
        }
    }

    private function FormatFlexDevices(array $devices): string
    {
        $lines = [];
        foreach ($devices as $d) {
            $type = ($d['__typename'] ?? '') === 'GridRewardBattery' ? $this->Translate('Battery') : $this->Translate('Vehicle');
            $name = $d['shortName'] ?? ($d['make'] ?? '?');
            [$st, , ] = $this->ParseState($d['state'] ?? []);

            $extra = [];
            if (array_key_exists('isPluggedIn', $d)) {
                $extra[] = $this->Translate('plugged in') . ': ' . ($d['isPluggedIn'] ? $this->Translate('yes') : $this->Translate('no'));
            }
            if (array_key_exists('isSmartChargingEnabled', $d)) {
                $extra[] = $this->Translate('smart charging') . ': ' . ($d['isSmartChargingEnabled'] ? $this->Translate('yes') : $this->Translate('no'));
            }
            if (array_key_exists('isSmartModeEnabled', $d)) {
                $extra[] = $this->Translate('smart mode') . ': ' . ($d['isSmartModeEnabled'] ? $this->Translate('yes') : $this->Translate('no'));
            }
            $line = $name . ' (' . $type . ') · ' . $st;
            if ($extra) {
                $line .= ' · ' . implode(' · ', $extra);
            }
            $lines[] = $line;
        }
        return implode("\n", $lines);
    }

    /** Eindeutiger Schlüssel eines Flex-Geräts für das Seit-wann-Tracking: "vehicle:<id>"/"battery:<id>". */
    private function FlexDeviceKey(array $device): string
    {
        $type = ($device['__typename'] ?? '') === 'GridRewardBattery' ? 'battery' : 'vehicle';
        $id = (string) ($device['vehicleId'] ?? $device['batteryId'] ?? '');
        return $type . ':' . $id;
    }

    /**
     * Pflegt den Zeitpunkt, seit dem ein Flex-Gerät durchgehend "Delivering" ist (Tibbers API liefert
     * nur den Momentanzustand, kein "seit wann"). Neue Flanke (vorher nicht/jetzt aktiv) -> Zeitstempel
     * jetzt setzen; nicht mehr aktive Geräte werden entfernt, damit eine erneute Flanke wieder bei
     * "jetzt" beginnt statt einen alten Zeitstempel fortzuschreiben.
     */
    private function UpdateFlexDeviceSince(array $devices): void
    {
        $sinceMap = json_decode($this->ReadAttributeStringSafe('FlexDeviceSince'), true);
        if (!is_array($sinceMap)) {
            $sinceMap = [];
        }
        $now = time();
        $activeKeys = [];
        foreach ($devices as $d) {
            if (!is_array($d)) {
                continue;
            }
            [, , $delivering] = $this->ParseState($d['state'] ?? []);
            if (!$delivering) {
                continue;
            }
            $key = $this->FlexDeviceKey($d);
            $activeKeys[] = $key;
            if (!isset($sinceMap[$key])) {
                $sinceMap[$key] = $now;
            }
        }
        foreach (array_keys($sinceMap) as $key) {
            if (!in_array($key, $activeKeys, true)) {
                unset($sinceMap[$key]);
            }
        }
        $this->WriteAttributeString('FlexDeviceSince', json_encode($sinceMap));
    }

    /**
     * Öffentlicher Vertrag (EMS-abgestimmt, 24.07.2026): meldet, welche Flex-Geräte Tibber GERADE
     * aktiv steuert - Grundlage dafür, dass das EMS eine externe Fremdsteuerung erkennt und andere
     * Ressourcen umleitet. KEIN Override-Mechanismus: Tibber steuert bei Fahrzeug/Speicher über die
     * Tesla-API bzw. den Hersteller-Kanal, komplett außerhalb des EMS - dieses Modul kann nur melden,
     * nicht eingreifen (siehe CLAUDE.md, Abschnitt Steuerhoheit).
     *
     * Rückgabe je aktuell aktivem Gerät (leer, wenn keins gerade liefert): ['contractVersion'=>'1.0',
     * 'type'=>'vehicle'|'battery'|'charger' (Letzteres bislang nie, Tibbers Schema kennt aktuell nur
     * die ersten beiden), 'deviceId'=>string (seit 2.0, siehe unten), 'name'=>string,
     * 'make'=>string (Tibbers Rohwert, unverändert), 'managedBy'=>'tibber' (fix), 'reason'=>string
     * (Klartext inkl. Uhrzeit), 'since'=>int (Unix, erste durchgehende Delivering-Flanke),
     * 'valid'=>bool (Verbindung gerade aktiv/frisch)].
     *
     * 'deviceId' (seit contractVersion 2.0, Bruch ggü. 1.0 - Typ- UND Bedeutungswechsel): Tibbers
     * eigene `vehicleId`/`batteryId` (String-UUID), vorher fälschlich immer als `0` (int) ausgegeben.
     * WICHTIG, unbedingt an Konsumenten kommunizieren: Das ist Tibbers INTERNE ID, KEINE VIN und
     * KEINE lokale Symcon-Instanz-ID - ohne eine manuell gepflegte Kreuzreferenz lässt sie sich nicht
     * automatisch einer lokalen Tessie-/GoodweET-Instanz zuordnen. Nutzen: stabil über mehrere Aufrufe
     * hinweg (unterscheidet zuverlässig mehrere Fahrzeuge/Speicher voneinander), aber kein Ersatz für
     * eine echte Cross-Reference. Leerer String, falls Tibber für dieses Gerät keine ID liefert.
     * 'name'/'make' bleiben der Weg zur menschenlesbaren Identifikation.
     */
    public function GetActiveControls(): array
    {
        if ($this->ActiveProvider() !== 'tibber') {
            return $this->ProviderActiveControls();
        }
        $status = json_decode($this->ReadAttributeStringSafe('LastRealStatus'), true);
        $devices = is_array($status['flexDevices'] ?? null) ? $status['flexDevices'] : [];
        $sinceMap = json_decode($this->ReadAttributeStringSafe('FlexDeviceSince'), true);
        if (!is_array($sinceMap)) {
            $sinceMap = [];
        }
        $valid = ((int) (@IPS_GetInstance($this->InstanceID)['InstanceStatus'] ?? 0)) === 102;

        $out = [];
        foreach ($devices as $d) {
            if (!is_array($d)) {
                continue;
            }
            [, $rawReason, $delivering] = $this->ParseState($d['state'] ?? []);
            if (!$delivering) {
                continue; // nur GERADE aktive Eingriffe, kein Verlauf
            }
            $key = $this->FlexDeviceKey($d);
            $since = (int) ($sinceMap[$key] ?? time());
            $reasonText = 'Grid Reward aktiv';
            if ($rawReason !== '') {
                $reasonText .= ' (' . $rawReason . ')';
            }
            $reasonText .= ' seit ' . date('H:i', $since);

            $out[] = [
                'contractVersion' => self::CONTRACT_ACTIVECONTROLS,
                'contractType'    => self::CONTRACT_TYPE_FLEX,
                'provider'        => 'tibber',
                'type'            => ($d['__typename'] ?? '') === 'GridRewardBattery' ? 'battery' : 'vehicle',
                'deviceId'        => (string) ($d['vehicleId'] ?? $d['batteryId'] ?? ''),
                'name'            => (string) ($d['shortName'] ?? ($d['make'] ?? '?')),
                'make'            => (string) ($d['make'] ?? ''),
                'managedBy'       => 'tibber',
                'reason'          => $reasonText,
                'since'           => $since,
                'valid'           => $valid,
            ];
        }
        return $out;
    }

    /**
     * Öffentlicher Vertrag (EMS-abgestimmt, 02.10.2026): ALLE bei Tibber für Grid Rewards
     * registrierten Geräte, unabhängig vom aktuellen Zustand (Ergänzung zu GetActiveControls(),
     * das bewusst nur GERADE aktiv liefernde Geräte zeigt - dort NICHT mitgeändert, bestehende
     * Konsumenten verlassen sich auf "Eintrag = liefert jetzt").
     *
     * Gedacht für die einmalige, vom Nutzer bestätigte Zuordnung eines Tibber-Geräts zu einer
     * lokalen Instanz (z. B. Wallbox/Fahrzeug) - KEIN Namensabgleich automatisch, siehe
     * MigrationsHubs eigene Lehre (Match nie über den Namen). deviceId bleibt Tibbers interne
     * UUID, keine VIN, keine lokale Symcon-ID.
     *
     * Rückgabe je bekanntem Gerät: ['contractVersion'=>'1.2', 'contractType'=>'flex', 'type'=>'vehicle'|'battery',
     * 'deviceId'=>string, 'name'=>string, 'make'=>string, 'isPluggedIn'=>bool|null (nur vehicle),
     * 'isSmartChargingEnabled'=>bool|null (nur vehicle), 'isSmartModeEnabled'=>bool|null (nur
     * battery), 'state'=>'available'|'unavailable'|'delivering'|'unknown' (Rohwert aus Tibbers
     * Zustandstyp, seit 1.2), 'stateReason'=>string (Rohtext: kind bzw. reasons bzw. reason, seit 1.2),
     * 'updatedAt'=>int (nur wenn bekannt: Unix-Zeitpunkt des letzten Statusempfangs, seit 1.2)].
     * `state`/`stateReason` werden bewusst NICHT interpretiert (EMS-Absprache 06.12.2026: Tibber steuert
     * die Batterie dauerhaft bei state 'available' und Smart-Modus an, GetActiveControls() bleibt dabei
     * leer - die Folgerung zieht der Konsument). Bewusst Tibbers getrennte Felder je Geräteart übernommen statt zu einem
     * gemeinsamen Flag zusammengefasst - ob "Smart Charging" (Fahrzeug) und "Smart Mode"
     * (Batterie) dieselbe Bedeutung haben, ist an keiner echten Batterie verifiziert (siehe
     * GetActiveControls()-Dokumentation: noch nie ein echter GridRewardBattery-Eintrag gesehen).
     * Leere Liste, wenn noch kein Status empfangen wurde (frisch angelegte Instanz).
     */
    public function GetFlexDevices(): array
    {
        if ($this->ActiveProvider() !== 'tibber') {
            return $this->ProviderFlexDevices();
        }
        $status = json_decode($this->ReadAttributeStringSafe('LastRealStatus'), true);
        $devices = is_array($status['flexDevices'] ?? null) ? $status['flexDevices'] : [];

        $updatedAt = $this->ReadAttributeIntegerSafe('LastRealStatusAt');
        $out = [];
        foreach ($devices as $d) {
            if (!is_array($d)) {
                continue;
            }
            $isBattery = ($d['__typename'] ?? '') === 'GridRewardBattery';
            $deviceState = is_array($d['state'] ?? null) ? $d['state'] : [];
            [, $stateReason] = $this->ParseState($deviceState);
            $entry = [
                'contractVersion'        => self::CONTRACT_FLEXDEVICES,
                'contractType'           => self::CONTRACT_TYPE_FLEX,
                'provider'               => 'tibber',
                'type'                   => $isBattery ? 'battery' : 'vehicle',
                'deviceId'               => (string) ($d['vehicleId'] ?? $d['batteryId'] ?? ''),
                'name'                   => (string) ($d['shortName'] ?? ($d['make'] ?? '?')),
                'make'                   => (string) ($d['make'] ?? ''),
                'isPluggedIn'            => $isBattery ? null : (bool) ($d['isPluggedIn'] ?? false),
                'isSmartChargingEnabled' => $isBattery ? null : (bool) ($d['isSmartChargingEnabled'] ?? false),
                'isSmartModeEnabled'     => $isBattery ? (bool) ($d['isSmartModeEnabled'] ?? false) : null,
                'state'                  => $this->RawStateName($deviceState),
                'stateReason'            => $stateReason,
            ];
            if ($updatedAt > 0) {
                $entry['updatedAt'] = $updatedAt;
            }
            $out[] = $entry;
        }
        return $out;
    }

    /** Rohwert des Tibber-Zustandstyps für den Vertrag (available|unavailable|delivering|unknown), nicht übersetzt. */
    private function RawStateName(array $state): string
    {
        switch ($state['__typename'] ?? '') {
            case 'GridRewardAvailable':
                return 'available';
            case 'GridRewardUnavailable':
                return 'unavailable';
            case 'GridRewardDelivering':
                return 'delivering';
            default:
                return 'unknown';
        }
    }

    /**
     * Öffentlicher Vertrag (EMS-abgestimmt, 24.07.2026): setzt EINE Smart-Charging-Einstellung eines
     * Tibber-Fahrzeugs (Abfahrtszeit je Wochentag, Mindest-Ladeschwelle, Smart-Charging an/aus, Solar-
     * Berücksichtigung) über dieselbe App-API/denselben Login wie Grid Rewards.
     *
     * WICHTIG: Die zugrundeliegende Mutation `setVehicleSettings` ist NICHT Teil von Tibbers
     * offizieller/dokumentierter API - Dietmar hat sie per Netzwerk-Mitschnitt (mitmproxy) aus der
     * eigenen App-Nutzung ermittelt. Kann sich ohne Ankündigung ändern.
     *
     * KEIN Zwei-Regler-Problem (mit EMS abgestimmt, siehe CLAUDE.md/Steuerhoheit): Setzt eine
     * Präferenz INNERHALB von Tibbers eigenem Smart-Charging-Algorithmus, keinen konkurrierenden
     * Schreibkanal wie bei go-e/InverterHub.
     *
     * $Key bewusst auf eine Allowlist beschränkt (ALLOWED_VEHICLE_SETTING_KEYS) - kein generischer
     * Freitext-Schreibzugriff auf beliebige Tibber-Einstellungen.
     *
     * $Value ist nullable und als String übergeben (einheitliche Aufrufschnittstelle), wird aber je
     * nach $Key-Art als jeweils NATIVER GraphQL-Typ gesendet (per Netzwerk-Mitschnitt verifiziert,
     * EMS-Sitzung 24.07.2026): isEnabled/isChargingOnOverProductionEnabled -> Bool (true/false ohne
     * Anführungszeichen), minChargeLimit -> Int (ohne Anführungszeichen), departureTimes.* -> String
     * ("HH:MM:SS") oder $Value === null -> echtes GraphQL-null (bestätigter Sentinel zum Löschen einer
     * Abfahrtszeit, kein leerer String).
     *
     * @return array ['contractVersion'=>'1.0', 'success'=>bool, 'error'=>string|null,
     *                'charging'=>array|null] - 'charging' enthält Tibbers Antwort
     *                (targetedStateOfCharge/targetedDepartureTime/departureTimes) zur Bestätigung.
     */
    public function SetVehicleSetting(string $VehicleId, string $Key, ?string $Value): array
    {
        $fail = function (string $error) {
            return ['contractVersion' => self::CONTRACT_SETVEHICLESETTING, 'success' => false, 'error' => $error, 'charging' => null];
        };

        if ($this->ActiveProvider() !== 'tibber') {
            return $fail($this->Translate('Setting a vehicle preference is only possible with Tibber.'));
        }
        if (!in_array($Key, self::ALLOWED_VEHICLE_SETTING_KEYS, true)) {
            return $fail(sprintf($this->Translate('Key not allowed: %s'), $Key));
        }
        if ($VehicleId === '') {
            return $fail($this->Translate('VehicleId is missing.'));
        }
        $homeId = $this->ReadPropertyStringSafe('Home_ID');
        if ($homeId === '' || $homeId === '0') {
            return $fail($this->Translate('No Grid Rewards home selected (Home_ID).'));
        }

        // Grobe, bewusst nicht überstrenge Plausibilitätsprüfung je Schlüsselart - Tibbers Backend
        // bleibt die maßgebliche Validierung, das hier fängt nur offensichtliche Tippfehler ab.
        // endsWith() statt fest verdrahteter substr()-Längen: Zwei der drei ursprünglichen
        // substr($Key, -N)-Vergleiche hatten ein falsches N (14 statt 15 Zeichen bei
        // ".minChargeLimit", 30 statt 34 bei ".isChargingOnOverProductionEnabled") und die jeweilige
        // Prüfung dadurch zu totem Code gemacht - beim isolierten Testen mit "52"/"80" aufgefallen.
        $endsWith = function (string $haystack, string $needle): bool {
            $len = strlen($needle);
            return $len === 0 || substr($haystack, -$len) === $needle;
        };
        $isBoolKey = $endsWith($Key, '.isEnabled') || $endsWith($Key, '.isChargingOnOverProductionEnabled');
        if ($isBoolKey && $Value !== 'true' && $Value !== 'false') {
            return $fail(sprintf($this->Translate('Value for %s must be "true" or "false", received: %s'), $Key, var_export($Value, true)));
        }
        if ($endsWith($Key, '.minChargeLimit')) {
            if ($Value === null || !preg_match('/^\d+$/', $Value) || ((int) $Value) % 5 !== 0 || (int) $Value < 0 || (int) $Value > 75) {
                return $fail(sprintf($this->Translate('Value for minChargeLimit must be a number from 0,5,10,...,75, received: %s'), var_export($Value, true)));
            }
        }
        if (strpos($Key, '.departureTimes.') !== false) {
            if ($Value !== null && !preg_match('/^\d{2}:\d{2}:\d{2}$/', $Value)) {
                return $fail(sprintf($this->Translate('Value for departureTimes must be "HH:MM:SS" or null (null deletes the departure time), received: %s'), var_export($Value, true)));
            }
        }

        if (!$this->EnsureToken()) {
            return $fail($this->Translate('No valid login token available.'));
        }

        // Werte als GraphQL-Literale einbetten statt Variablen zu deklarieren (Typname des
        // Settings-Eingabeobjekts ist wegen deaktivierter Introspektion nicht bekannt). Tibber erwartet
        // je $Key den NATIVEN GraphQL-Typ, kein einheitliches String-Encoding (per Netzwerk-Mitschnitt
        // verifiziert) - Bool/Int müssen daher unquoted als Literal-Token gesendet werden, sonst nimmt
        // Tibber sie als String entgegen statt als Bool/Int. $isBoolKey- und minChargeLimit-Werte sind
        // oben bereits auf 'true'/'false' bzw. Ziffern geprüft, daher hier ohne erneute Fehlerbehandlung
        // direkt als Zahlen-/Bool-Literal einsetzbar.
        if ($Value === null) {
            $valueLit = 'null';
        } elseif ($isBoolKey) {
            $valueLit = $Value; // bereits auf 'true'/'false' geprüft - gültiges GraphQL-Bool-Literal
        } elseif ($endsWith($Key, '.minChargeLimit')) {
            $valueLit = (string) (int) $Value; // bereits auf /^\d+$/ geprüft - gültiges GraphQL-Int-Literal
        } else {
            $valueLit = json_encode($Value); // z. B. departureTimes.* - GraphQL-String-Literal, korrekt escapet
        }
        $mutation = 'mutation { me { setVehicleSettings(id: ' . json_encode($VehicleId) . ', homeId: ' . json_encode($homeId)
            . ', settings: [{key: ' . json_encode($Key) . ', value: ' . $valueLit . '}]) {'
            . ' id name isAlive isCharging smartChargingStatus'
            . ' charging { targetedStateOfCharge targetedDepartureTime departureTimes { weekday time { hours minutes } } }'
            . ' } } }';

        $result = $this->HttpPost(self::GQL_URL, json_encode(['query' => $mutation]), true);
        if ($result === null) {
            return $fail($this->Translate('Request failed (network/HTTP error).'));
        }
        if (isset($result['errors'])) {
            return $fail(sprintf($this->Translate('Tibber reports an error: %s'), json_encode($result['errors'])));
        }
        $data = $result['data']['me']['setVehicleSettings'] ?? null;
        if (!is_array($data)) {
            return $fail(sprintf($this->Translate('Unexpected response structure: %s'), json_encode($result)));
        }

        return [
            'contractVersion' => self::CONTRACT_SETVEHICLESETTING,
            'success'         => true,
            'error'           => null,
            'charging'        => is_array($data['charging'] ?? null) ? $data['charging'] : null,
        ];
    }

    // ---------------------------------------------------------------------
    // Variablen & Profile
    // ---------------------------------------------------------------------

    private function RegisterProfiles(): void
    {
        if (!IPS_VariableProfileExists('Tibber.Reward')) {
            IPS_CreateVariableProfile('Tibber.Reward', VARIABLETYPE_FLOAT);
            IPS_SetVariableProfileDigits('Tibber.Reward', 2);
            IPS_SetVariableProfileIcon('Tibber.Reward', 'Euro');
            IPS_SetVariableProfileText('Tibber.Reward', '', ' €');
        }
        if (!IPS_VariableProfileExists('Tibber.RatePerKWh')) {
            IPS_CreateVariableProfile('Tibber.RatePerKWh', VARIABLETYPE_FLOAT);
            IPS_SetVariableProfileDigits('Tibber.RatePerKWh', 3);
            IPS_SetVariableProfileIcon('Tibber.RatePerKWh', 'Euro');
            IPS_SetVariableProfileText('Tibber.RatePerKWh', '', ' €/kWh');
        }
        if (!IPS_VariableProfileExists('Tibber.PricePerKWh')) {
            IPS_CreateVariableProfile('Tibber.PricePerKWh', VARIABLETYPE_FLOAT);
            // 4 Nachkommastellen: Tibber liefert den Preis so fein, und bei einer Rechnungsprüfung
            // schlägt eine Rundung auf 3 Stellen bereits mit rund 0,3 ct/kWh zu Buche.
            IPS_SetVariableProfileDigits('Tibber.PricePerKWh', 4);
            IPS_SetVariableProfileIcon('Tibber.PricePerKWh', 'Euro');
            IPS_SetVariableProfileText('Tibber.PricePerKWh', '', ' €/kWh');
        }
        if (!IPS_VariableProfileExists('Tibber.GridRewardMode')) {
            IPS_CreateVariableProfile('Tibber.GridRewardMode', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileIcon('Tibber.GridRewardMode', 'Energy');
        }
        // Assoziationen außerhalb der Existenzprüfung, damit Bestandsinstallationen aktualisiert werden
        IPS_SetVariableProfileAssociation('Tibber.GridRewardMode', 0, $this->Translate('Normal'), '', 0x9FB0C0);
        IPS_SetVariableProfileAssociation('Tibber.GridRewardMode', 1, $this->Translate('Car charging'), '', 0x2BB3C0);
        IPS_SetVariableProfileAssociation('Tibber.GridRewardMode', 2, $this->Translate('Grid reward: charge'), '', 0x27D07F);
        IPS_SetVariableProfileAssociation('Tibber.GridRewardMode', 3, $this->Translate('Grid reward: curtailment'), '', 0xE8A13A);
    }

    private function RegisterVariables(): void
    {
        // Alt-Variable Tile (~HTMLBox) entfernen – die Kachel ist jetzt das separate Modul TibberGridRewardTile.
        $this->MaintainVariable('Tile', '', VARIABLETYPE_STRING, '', 0, false);

        $pos = 0;
        $this->MaintainVariable('Delivering', $this->Translate('Grid Reward active'), VARIABLETYPE_BOOLEAN, '~Alert', $pos++, true);
        $this->MaintainVariable('State', $this->Translate('Status'), VARIABLETYPE_STRING, '', $pos++, true);
        $this->MaintainVariable('StateReason', $this->Translate('Status detail'), VARIABLETYPE_STRING, '', $pos++, true);
        $this->MaintainVariable('RewardCurrentMonth', $this->Translate('Reward current month'), VARIABLETYPE_FLOAT, 'Tibber.Reward', $pos++, true);
        $this->MaintainVariable('RewardAllTime', $this->Translate('Reward total'), VARIABLETYPE_FLOAT, 'Tibber.Reward', $pos++, true);
        $this->MaintainVariable('Currency', $this->Translate('Currency'), VARIABLETYPE_STRING, '', $pos++, true);
        $this->MaintainVariable('FlexDeviceCount', $this->Translate('Flex devices'), VARIABLETYPE_INTEGER, '', $pos++, true);
        $this->MaintainVariable('FlexDevices', $this->Translate('Flex device list'), VARIABLETYPE_STRING, '', $pos++, true);

        // Wallbox-Aggregation / EMS
        $this->MaintainVariable('WallboxPowerTotal', $this->Translate('Wallbox power (total)'), VARIABLETYPE_FLOAT, '~Watt', $pos++, true);
        $this->MaintainVariable('GridRewardWallboxRequest', $this->Translate('Grid import request'), VARIABLETYPE_FLOAT, '~Watt', $pos++, true);
        $this->MaintainVariable('GridRewardMode', $this->Translate('Grid reward mode'), VARIABLETYPE_INTEGER, 'Tibber.GridRewardMode', $pos++, true);
        $this->MaintainVariable('WallboxCharging', $this->Translate('Wallbox charging'), VARIABLETYPE_BOOLEAN, '~Switch', $pos++, true);
        $this->MaintainVariable('DataValid', $this->Translate('Wallbox data valid'), VARIABLETYPE_BOOLEAN, '~Switch', $pos++, true);

        // Energie-Statistik
        $this->MaintainVariable('GridRewardEnergyEvent', $this->Translate('Grid reward energy (event)'), VARIABLETYPE_FLOAT, '~Electricity', $pos++, true);
        $this->MaintainVariable('GridRewardEnergyToday', $this->Translate('Grid reward energy (today)'), VARIABLETYPE_FLOAT, '~Electricity', $pos++, true);
        $this->MaintainVariable('GridRewardEnergyMonth', $this->Translate('Grid reward energy (month)'), VARIABLETYPE_FLOAT, '~Electricity', $pos++, true);
        $this->MaintainVariable('GridRewardEnergyTotal', $this->Translate('Grid reward energy (total)'), VARIABLETYPE_FLOAT, '~Electricity', $pos++, true);
        $this->MaintainVariable('GridRewardEffectiveRate', $this->Translate('Effective reward rate'), VARIABLETYPE_FLOAT, 'Tibber.RatePerKWh', $pos++, true);

        // Einsatz-Log
        $this->MaintainVariable('LastEventStart', $this->Translate('Last event start'), VARIABLETYPE_INTEGER, '~UnixTimestamp', $pos++, true);
        $this->MaintainVariable('LastEventEnd', $this->Translate('Last event end'), VARIABLETYPE_INTEGER, '~UnixTimestamp', $pos++, true);
        $this->MaintainVariable('LastEventDuration', $this->Translate('Last event duration'), VARIABLETYPE_STRING, '', $pos++, true);
        $this->MaintainVariable('LastEventEnergy', $this->Translate('Last event energy'), VARIABLETYPE_FLOAT, '~Electricity', $pos++, true);
    }

    private function SetValueIfExists(string $ident, $value): void
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($id !== false && $id > 0) {
            $this->SetValue($ident, $value);
        }
    }

    private function GetValueSafe(string $ident)
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        return ($id !== false && $id > 0) ? GetValue($id) : 0;
    }

    // ---------------------------------------------------------------------
    // Wallbox-Aggregation, Energie-Statistik, Einsatz-Log
    // ---------------------------------------------------------------------

    private function RegisterWallboxMessages(): void
    {
        // alte VM_UPDATE-Registrierungen und Referenzen lösen
        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $msg) {
                if ($msg === VM_UPDATE) {
                    $this->UnregisterMessage($senderID, VM_UPDATE);
                }
            }
        }
        foreach ($this->GetReferenceList() as $ref) {
            $this->UnregisterReference($ref);
        }

        foreach ($this->GetWallboxRows() as $r) {
            foreach (['PowerID', 'EnergyID'] as $col) {
                $vid = (int) ($r[$col] ?? 0);
                if ($vid > 0 && IPS_VariableExists($vid)) {
                    $this->RegisterReference($vid);
                    $this->RegisterMessage($vid, VM_UPDATE);
                }
            }
        }
    }

    private function GetWallboxRows(): array
    {
        $rows = json_decode($this->ReadPropertyStringSafe('Wallboxes'), true);
        if (!is_array($rows)) {
            return [];
        }
        // nur aktive Zeilen
        return array_values(array_filter($rows, static function ($r) {
            return !empty($r['Active']);
        }));
    }

    private function SumWallboxes(bool $fire = true): void
    {
        $maxAge = $this->ReadPropertyIntegerSafe('MaxAge');
        $total = 0.0;
        $allValid = true;
        $anyActive = false;

        foreach ($this->GetWallboxRows() as $r) {
            $vid = (int) ($r['PowerID'] ?? 0);
            if ($vid <= 0 || !IPS_VariableExists($vid)) {
                $allValid = false;
                continue;
            }
            $anyActive = true;
            $factor = (float) ($r['Factor'] ?? 1);
            if ($factor == 0.0) {
                $factor = 1.0;
            }
            if ($maxAge > 0) {
                $info = IPS_GetVariable($vid);
                if ((time() - (int) $info['VariableUpdated']) > $maxAge) {
                    $allValid = false; // veralteter Messwert -> nicht mitzählen
                    continue;
                }
            }
            $total += (float) GetValue($vid) * $factor;
        }

        $charging = $total > $this->ReadPropertyFloatSafe('ChargingThreshold');
        $this->SetValueIfExists('WallboxPowerTotal', $total);
        $this->SetValueIfExists('WallboxCharging', $charging);
        $this->SetValueIfExists('DataValid', $anyActive ? $allValid : true);

        $this->UpdateMode($charging);
        $mode = (int) $this->GetValueSafe('GridRewardMode');
        // „Wallbox aus Netz" gilt, wenn das Auto lädt – normal (1) oder bei Grid-Reward-Laden (2).
        $request = ($mode === 1 || $mode === 2) ? $total : 0.0;
        $this->SetValueIfExists('GridRewardWallboxRequest', $request);

        try {
            $this->evaluateDataActions($fire);
        } catch (Throwable $e) {
            $this->SendDebug(__FUNCTION__, 'Automation-Fehler: ' . $e->getMessage(), 0);
        }
    }

    /**
     * Setzt den EMS-Modus und steuert die Energie-/Log-Flanken (Grid-Reward-Laden = excess = Modus 2).
     */
    private function UpdateMode(bool $charging): void
    {
        $delivering = (bool) $this->GetValueSafe('Delivering');
        $reason = (string) $this->GetValueSafe('StateReason');
        $newMode = $this->DetermineMode($delivering, $reason, $charging);
        $oldMode = (int) $this->GetValueSafe('GridRewardMode');

        if ($newMode === 2 && $oldMode !== 2) {
            $this->StartGridRewardEvent();
        } elseif ($newMode !== 2 && $oldMode === 2) {
            $this->EndGridRewardEvent();
        }
        $this->SetValueIfExists('GridRewardMode', $newMode);
    }

    // ---------------------------------------------------------------------
    // Bedingungs-Regelwerk "Wenn -> Dann" (Portierung von StromGedachtWidget, um Actions[] je Regel
    // erweitert – ein Grid-Reward-Übergang braucht typischerweise mehrere Datenpunkte gleichzeitig).
    // ---------------------------------------------------------------------

    /**
     * Liest die Bedingungsliste einer Regel, egal ob im neuen Mehrfach-Format
     * ({Conditions:[{Source,Op,Compare},...]}) oder im alten flachen Format
     * (Source/Op/Compare direkt in der Regel) gespeichert. Alle Bedingungen
     * werden mit UND verknüpft ausgewertet.
     */
    private function normalizeRuleConditions(array $rule): array
    {
        if (isset($rule['Conditions']) && is_array($rule['Conditions'])) {
            $out = [];
            foreach ($rule['Conditions'] as $c) {
                if (!is_array($c)) {
                    continue;
                }
                $src = (string) ($c['Source'] ?? '');
                if ($src === '') {
                    continue;
                }
                $out[] = ['Source' => $src, 'Op' => (string) ($c['Op'] ?? 'true'), 'Compare' => (string) ($c['Compare'] ?? '')];
            }
            return $out;
        }
        $src = (string) ($rule['Source'] ?? '');
        if ($src === '') {
            return [];
        }
        return [['Source' => $src, 'Op' => (string) ($rule['Op'] ?? 'true'), 'Compare' => (string) ($rule['Compare'] ?? '')]];
    }

    /**
     * Liest die Aktionsliste einer Regel. Drei mögliche Formate, geprüft in dieser Reihenfolge:
     *  1) {Actions:[{Target,Action,Value},...]} – reiches Format des Kachel-Editors, beliebig viele.
     *  2) Target1/Action1/Value1/Target2/Action2/Value2 – flache Spalten der klassischen Formular-
     *     Liste (Tibber-Erweiterung ggü. StromGedacht: 2 Datenpunkte je Zeile, da ein Grid-Reward-
     *     Übergang typischerweise EMS-Betriebsmodus + Leistungssollwert gleichzeitig braucht).
     *  3) Target/Action/Value – einzelnes Ziel (Fallback, z. B. sehr alte Fremd-Daten).
     */
    private function normalizeRuleActions(array $rule): array
    {
        if (isset($rule['Actions']) && is_array($rule['Actions'])) {
            $out = [];
            foreach ($rule['Actions'] as $a) {
                if (!is_array($a) || (int) ($a['Target'] ?? 0) <= 0) {
                    continue;
                }
                $out[] = [
                    'Target' => (int) $a['Target'],
                    'Action' => (string) ($a['Action'] ?? 'on'),
                    'Value'  => (string) ($a['Value'] ?? ''),
                ];
            }
            return $out;
        }

        if (isset($rule['Target1']) || isset($rule['Target2'])) {
            $out = [];
            foreach ([1, 2] as $n) {
                $t = (int) ($rule['Target' . $n] ?? 0);
                if ($t <= 0) {
                    continue;
                }
                $out[] = [
                    'Target' => $t,
                    'Action' => (string) ($rule['Action' . $n] ?? 'on'),
                    'Value'  => (string) ($rule['Value' . $n] ?? ''),
                ];
            }
            return $out;
        }

        $t = (int) ($rule['Target'] ?? 0);
        if ($t <= 0) {
            return [];
        }
        return [['Target' => $t, 'Action' => (string) ($rule['Action'] ?? 'on'), 'Value' => (string) ($rule['Value'] ?? '')]];
    }

    /**
     * Setzt Zielvariable per Aktion (wenn vorhanden) oder direkt per SetValue. Der Platzhalter
     * „WALLBOX" (beliebige Groß-/Kleinschreibung) im Wert wird durch die aktuell benötigte
     * Wallbox-Leistung ersetzt (Tibber-Erweiterung ggü. StromGedacht).
     */
    private function applyActionToVariable(int $vid, string $action, string $rawValue, string $context): bool
    {
        if ($vid <= 0 || !IPS_VariableExists($vid)) {
            $this->SendDebug('Aktion', sprintf('%s: Zielvariable #%d existiert nicht', $context, $vid), 0);
            return false;
        }

        $var = IPS_GetVariable($vid);
        switch ($action) {
            case 'off':
                $value = false;
                break;
            case 'toggle':
                $value = !(bool) GetValue($vid);
                break;
            case 'value':
                $resolved = (strtoupper(trim($rawValue)) === 'WALLBOX')
                    ? (string) $this->GetValueSafe('GridRewardWallboxRequest')
                    : $rawValue;
                $value = $this->castToVariableType($resolved, (int) $var['VariableType']);
                break;
            case 'on':
            default:
                $value = true;
                break;
        }
        // Bool-Aktionen auf Nicht-Bool-Variablen sinnvoll abbilden (0/1)
        if (is_bool($value) && (int) $var['VariableType'] !== VARIABLETYPE_BOOLEAN) {
            $value = $this->castToVariableType($value ? '1' : '0', (int) $var['VariableType']);
        }

        $hasAction = ((int) $var['VariableAction'] > 0 || (int) $var['VariableCustomAction'] > 0);
        $ok = $hasAction ? @RequestAction($vid, $value) : @SetValue($vid, $value);

        $this->SendDebug('Aktion', sprintf(
            '%s -> %s #%d = %s (%s)',
            $context,
            $hasAction ? 'RequestAction' : 'SetValue',
            $vid,
            json_encode($value),
            ($ok === false) ? 'FEHLER' : 'ok'
        ), 0);
        return $ok !== false;
    }

    /** Wandelt den Regel-Wert (Text) in den Typ der Zielvariable um. */
    private function castToVariableType(string $raw, int $type)
    {
        $raw = trim($raw);
        switch ($type) {
            case VARIABLETYPE_BOOLEAN:
                return in_array(strtolower($raw), ['1', 'true', 'wahr', 'ja', 'yes', 'on', 'ein', 'an'], true);
            case VARIABLETYPE_INTEGER:
                return (int) $raw;
            case VARIABLETYPE_FLOAT:
                return (float) str_replace(',', '.', $raw);
            default:
                return $raw;
        }
    }

    /**
     * Wertet alle Wenn->Dann-Regeln aus. Flankengesteuert: eine Regel feuert nur, wenn ihre Bedingung
     * von unerfüllt auf erfüllt wechselt (bzw. bei 'change', wenn sich der Wert ändert) – nicht bei
     * jeder Datenmeldung erneut. Ausnahme: Aktionen mit dem Wert-Platzhalter „WALLBOX" werden
     * fortlaufend nachgeführt, solange die Bedingung erfüllt bleibt (mit Änderungs-Schutz pro
     * Zielvariable), damit der Leistungssollwert der tatsächlichen Wallbox-Last folgt.
     * $fire=false aktualisiert nur den Zustand ohne auszulösen (Baseline nach Übernehmen, verhindert
     * Fehlauslösungen durch alte Flanken).
     */
    private function evaluateDataActions(bool $fire = true): void
    {
        $rules = json_decode($this->ReadPropertyStringSafe('DataActions'), true);
        if (!is_array($rules)) {
            $rules = [];
        }
        $state = json_decode($this->ReadAttributeStringSafe('RuleState'), true);
        if (!is_array($state)) {
            $state = [];
        }
        $stateChanged = false;
        $lastVals = json_decode($this->ReadAttributeStringSafe('LastAppliedValues'), true);
        if (!is_array($lastVals)) {
            $lastVals = [];
        }
        $lastValsChanged = false;

        foreach ($rules as $i => $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $key = (string) $i;

            $conditions = $this->normalizeRuleConditions($rule);
            if (count($conditions) === 0) {
                continue;
            }

            $prevState = $state[$key] ?? null;
            if (is_array($prevState) && !array_key_exists('overall', $prevState)) {
                $prevState = null;
            }
            $prevVals = is_array($prevState['vals'] ?? null) ? $prevState['vals'] : [];

            $newVals = [];
            $allSatisfied = true;
            $hasMomentary = false;
            $sourcesValid = true;

            foreach ($conditions as $ci => $cond) {
                $vid = @IPS_GetObjectIDByIdent($cond['Source'], $this->InstanceID);
                if ($vid === false || $vid <= 0) {
                    $sourcesValid = false;
                    break;
                }
                $cur = GetValue($vid);
                $serial = json_encode($cur);
                $newVals[$ci] = $serial;

                if ($cond['Op'] === 'change') {
                    $hasMomentary = true;
                    $changed = array_key_exists($ci, $prevVals) && ($prevVals[$ci] !== $serial);
                    if (!$changed) {
                        $allSatisfied = false;
                    }
                } elseif (!$this->evalRuleCondition($cur, $cond['Op'], $cond['Compare'])) {
                    $allSatisfied = false;
                }
            }

            if (!$sourcesValid) {
                continue;
            }

            if ($hasMomentary) {
                $fireNow = $allSatisfied;
            } else {
                $prevOverall = (bool) ($prevState['overall'] ?? false);
                $fireNow = ($prevState !== null) && !$prevOverall && $allSatisfied;
            }

            $newState = ['overall' => $allSatisfied, 'vals' => $newVals];
            if ($prevState === null || ($prevState['overall'] ?? null) !== $allSatisfied || ($prevState['vals'] ?? null) !== $newVals) {
                $state[$key] = $newState;
                $stateChanged = true;
            }

            if (!$fire || !(bool) ($rule['Active'] ?? true)) {
                continue;
            }

            foreach ($this->normalizeRuleActions($rule) as $ai => $act) {
                $isLive = ($act['Action'] === 'value') && (strtoupper(trim($act['Value'])) === 'WALLBOX');
                $context = 'Automation ' . $this->describeDataAction($rule) . ' [' . $ai . ']';

                if ($isLive) {
                    if (!$allSatisfied) {
                        continue; // nur solange die Bedingung erfüllt bleibt live nachführen
                    }
                    $wallboxRequest = (float) $this->GetValueSafe('GridRewardWallboxRequest');
                    $dedupKey = (string) $act['Target'];
                    $prevVal = $lastVals[$dedupKey] ?? null;
                    if ($prevVal !== null && is_numeric($prevVal) && abs((float) $prevVal - $wallboxRequest) < 1.0) {
                        continue; // keine relevante Änderung -> nicht spammen
                    }
                    if ($this->applyActionToVariable($act['Target'], 'value', (string) $wallboxRequest, $context)) {
                        $lastVals[$dedupKey] = $wallboxRequest;
                        $lastValsChanged = true;
                    }
                } elseif ($fireNow) {
                    $this->applyActionToVariable($act['Target'], $act['Action'], $act['Value'], $context);
                }
            }
        }

        foreach (array_keys($state) as $k) {
            if (!isset($rules[(int) $k])) {
                unset($state[$k]);
                $stateChanged = true;
            }
        }
        if ($stateChanged) {
            $this->WriteAttributeString('RuleState', json_encode($state));
        }
        if ($lastValsChanged) {
            $this->WriteAttributeString('LastAppliedValues', json_encode($lastVals));
        }
    }

    /** Prüft, ob der aktuelle Wert die Bedingung erfüllt. */
    private function evalRuleCondition($cur, string $op, string $cmp): bool
    {
        switch ($op) {
            case 'true':
                return (bool) $cur === true;
            case 'false':
                return (bool) $cur === false;
            case 'change':
                return false; // Sonderfall, wird über den Wertvergleich behandelt
        }

        $cmp = trim($cmp);
        if (is_bool($cur)) {
            $cur = $cur ? 1 : 0;
        }
        $numeric = is_numeric($cur) && is_numeric(str_replace(',', '.', $cmp));
        if ($numeric) {
            $a = (float) $cur;
            $b = (float) str_replace(',', '.', $cmp);
        } else {
            $a = (string) $cur;
            $b = $cmp;
        }

        switch ($op) {
            case 'eq':
                return $numeric ? (abs($a - $b) < 1e-9) : (strcasecmp($a, $b) === 0);
            case 'ne':
                return $numeric ? (abs($a - $b) >= 1e-9) : (strcasecmp($a, $b) !== 0);
            case 'gt':
                return $numeric && $a > $b;
            case 'ge':
                return $numeric && $a >= $b;
            case 'lt':
                return $numeric && $a < $b;
            case 'le':
                return $numeric && $a <= $b;
        }
        return false;
    }

    /** Menschenlesbare Beschreibung einer einzelnen Bedingung, z. B. „Grid-Reward-Modus = 2". */
    private function describeCondition(array $cond): string
    {
        $opText = [
            'true' => $this->Translate('turns ON'), 'false' => $this->Translate('turns OFF'), 'change' => $this->Translate('changes'),
            'eq' => '=', 'ne' => '≠', 'gt' => '>', 'ge' => '≥', 'lt' => '<', 'le' => '≤',
        ];

        $srcIdent = (string) ($cond['Source'] ?? '');
        $srcName = $srcIdent;
        foreach ($this->getAutomationSourceOptions() as $o) {
            if ($o['value'] === $srcIdent) {
                $srcName = $o['caption'];
                break;
            }
        }

        $op = (string) ($cond['Op'] ?? 'true');
        $condText = $opText[$op] ?? $op;
        if (!in_array($op, ['true', 'false', 'change'], true)) {
            $condText .= ' ' . (string) ($cond['Compare'] ?? '');
        }

        return $srcName . ' ' . $condText;
    }

    /** Menschenlesbare Beschreibung einer Regel (Bedingungen mit UND, Aktionen mit "+"). */
    private function describeDataAction(array $rule): string
    {
        $conditions = $this->normalizeRuleConditions($rule);
        $condParts = array_map([$this, 'describeCondition'], $conditions);
        $condText = (count($condParts) > 0) ? implode(' ' . $this->Translate('AND') . ' ', $condParts) : '?';

        $actionParts = [];
        foreach ($this->normalizeRuleActions($rule) as $act) {
            $tVid = (int) $act['Target'];
            $tName = ($tVid > 0 && IPS_VariableExists($tVid)) ? IPS_GetName($tVid) : ('#' . $tVid);
            switch ($act['Action']) {
                case 'off':
                    $actionParts[] = sprintf($this->Translate('Switch off %s'), $tName);
                    break;
                case 'toggle':
                    $actionParts[] = sprintf($this->Translate('Toggle %s'), $tName);
                    break;
                case 'value':
                    $actionParts[] = $tName . ' = ' . $act['Value'];
                    break;
                default:
                    $actionParts[] = sprintf($this->Translate('Switch on %s'), $tName);
                    break;
            }
        }
        $doText = (count($actionParts) > 0) ? implode(' + ', $actionParts) : '?';

        return sprintf($this->Translate('If %s → %s'), $condText, $doText);
    }

    /**
     * Daten für den Regel-Editor der Kachel: Datenpunkte (Quellen) und schaltbare Zielvariablen mit
     * Objektbaum-Pfad. JSON: {sources:[{v,c}], targets:[{v,c,p}]}
     */
    public function GetDataActionEditor(): string
    {
        $sources = [];
        foreach ($this->getAutomationSourceOptions() as $o) {
            $sources[] = ['v' => $o['value'], 'c' => $o['caption']];
        }

        $targets = [];
        foreach (IPS_GetVariableList() as $vid) {
            $var = IPS_GetVariable($vid);
            if ((int) $var['VariableAction'] <= 0 && (int) $var['VariableCustomAction'] <= 0) {
                continue;
            }
            $targets[] = ['v' => $vid, 'c' => IPS_GetName($vid), 'p' => IPS_GetLocation($vid)];
            if (count($targets) >= 1000) {
                break;
            }
        }
        usort($targets, function ($a, $b) {
            return strcasecmp($a['p'], $b['p']);
        });

        return json_encode(['sources' => $sources, 'targets' => $targets]);
    }

    /** Regeln als JSON für die Kachel: [{i, text, active, rule}] */
    public function GetDataActions(): string
    {
        $rules = json_decode($this->ReadPropertyStringSafe('DataActions'), true);
        $out = [];
        if (is_array($rules)) {
            foreach ($rules as $i => $rule) {
                if (!is_array($rule)) {
                    continue;
                }
                $out[] = [
                    'i'      => $i,
                    'text'   => $this->describeDataAction($rule),
                    'active' => (bool) ($rule['Active'] ?? true),
                    'rule'   => [
                        'Conditions' => $this->normalizeRuleConditions($rule),
                        'Actions'    => $this->normalizeRuleActions($rule),
                    ],
                ];
            }
        }
        return json_encode($out);
    }

    /**
     * Legt eine Regel an oder überschreibt sie ($Index < 0 = anhängen).
     * $RuleJSON: {Active, Conditions:[{Source,Op,Compare},...] (UND), Actions:[{Target,Action,Value},...]}
     */
    public function SetDataAction(int $Index, string $RuleJSON): void
    {
        $in = json_decode($RuleJSON, true);
        if (!is_array($in)) {
            return;
        }
        $ops = ['true', 'false', 'eq', 'ne', 'gt', 'ge', 'lt', 'le', 'change'];
        $acts = ['on', 'off', 'toggle', 'value'];

        $conditions = [];
        foreach ((array) ($in['Conditions'] ?? []) as $c) {
            if (!is_array($c)) {
                continue;
            }
            $src = trim((string) ($c['Source'] ?? ''));
            if ($src === '') {
                continue;
            }
            $conditions[] = [
                'Source'  => $src,
                'Op'      => in_array(($c['Op'] ?? ''), $ops, true) ? (string) $c['Op'] : 'true',
                'Compare' => (string) ($c['Compare'] ?? ''),
            ];
        }
        $conditions = array_slice($conditions, 0, 5);
        if (count($conditions) === 0) {
            return;
        }

        $actions = [];
        foreach ((array) ($in['Actions'] ?? []) as $a) {
            if (!is_array($a)) {
                continue;
            }
            $target = (int) ($a['Target'] ?? 0);
            if ($target <= 0) {
                continue;
            }
            $actions[] = [
                'Target' => $target,
                'Action' => in_array(($a['Action'] ?? ''), $acts, true) ? (string) $a['Action'] : 'on',
                'Value'  => (string) ($a['Value'] ?? ''),
            ];
        }
        $actions = array_slice($actions, 0, 6);
        if (count($actions) === 0) {
            return;
        }

        $rule = [
            'Active'     => (bool) ($in['Active'] ?? true),
            'Conditions' => $conditions,
            // Erste Bedingung zusätzlich flach spiegeln, für die klassische Formular-Liste
            'Source'     => $conditions[0]['Source'],
            'Op'         => $conditions[0]['Op'],
            'Compare'    => $conditions[0]['Compare'],
            'Actions'    => $actions,
        ];

        $rules = json_decode($this->ReadPropertyStringSafe('DataActions'), true);
        if (!is_array($rules)) {
            $rules = [];
        }
        if ($Index >= 0 && isset($rules[$Index])) {
            $rules[$Index] = $rule;
        } else {
            $rules[] = $rule;
        }
        IPS_SetProperty($this->InstanceID, 'DataActions', json_encode(array_values($rules)));
        IPS_ApplyChanges($this->InstanceID);
    }

    public function DeleteDataAction(int $Index): void
    {
        $rules = json_decode($this->ReadPropertyStringSafe('DataActions'), true);
        if (!is_array($rules) || !isset($rules[$Index])) {
            return;
        }
        unset($rules[$Index]);
        IPS_SetProperty($this->InstanceID, 'DataActions', json_encode(array_values($rules)));
        IPS_ApplyChanges($this->InstanceID);
    }

    /** Aktiviert/deaktiviert eine Regel (z. B. aus der Kachel). */
    public function SetDataActionActive(int $Index, bool $Active): void
    {
        $rules = json_decode($this->ReadPropertyStringSafe('DataActions'), true);
        if (!is_array($rules) || !isset($rules[$Index]) || !is_array($rules[$Index])) {
            return;
        }
        if ((bool) ($rules[$Index]['Active'] ?? true) === $Active) {
            return;
        }
        $rules[$Index]['Active'] = $Active;
        IPS_SetProperty($this->InstanceID, 'DataActions', json_encode($rules));
        IPS_ApplyChanges($this->InstanceID);
    }

    /**
     * Zugangsdaten stehen nur in Attributen. Die früheren Formularfelder gibt es nicht mehr; die Eigenschaften
     * Password/PriceApiToken bleiben registriert (kein Bruch, z. B. für eigene Skripte). Ein neuer Wert dort wird
     * einmal übernommen. Die Eigenschaft wird nicht mehr geleert (kein IPS_SetProperty/IPS_ApplyChanges auf die
     * eigene Instanz, SUITE.md 9l); die Prüfsumme verhindert, dass ein alter Wert eine spätere Anmeldung überschreibt.
     */
    private function AdoptCredentialProperties(): void
    {
        $password = $this->ReadPropertyStringSafe('Password');
        if ($password !== '' && md5($password) !== $this->ReadAttributeStringSafe('PasswordPropHash')) {
            $this->WriteAttributeString('PasswordSecret', $password);
            $this->WriteAttributeString('PasswordPropHash', md5($password));
        }
        // Beim Einfügen mitkopierte Leerzeichen/Zeilenumbrüche entfernen; eine reine Leereingabe
        // überschreibt den gespeicherten Zugangsschlüssel nicht.
        $token = trim($this->ReadPropertyStringSafe('PriceApiToken'));
        if ($token !== '' && md5($token) !== $this->ReadAttributeStringSafe('TokenPropHash')) {
            $this->WriteAttributeString('PriceApiTokenSecret', $token);
            $this->WriteAttributeString('TokenPropHash', md5($token));
        }
    }

    /**
     * Grid-Rewards-App-Passwort (Attribut, nicht Property - siehe AdoptCredentialProperties).
     * (string)-Cast bewusst: ReadAttributeString() liefert `false` statt eines Strings, wenn das
     * Attribut (noch) nicht registriert ist (z. B. wenn diese Methode während eines Kernel-/
     * Modul-Reloads vor Create() aufgerufen wird) - ohne den Cast bricht der strikte Rückgabetyp
     * `: string` das mit einem TypeError ab und reißt jeden Aufrufer mit (Fund: OCPPHub-Sitzung,
     * 31.08.2026, echter Absturz bei GetPriceApiToken() über GetPriceCurve() -> Dashboard).
     */
    private function GetPasswordSecret(): string
    {
        return (string) $this->ReadAttributeStringSafe('PasswordSecret');
    }

    /** Personal Access Token der offiziellen Tibber-API (Attribut, nicht Property). Cast-Begründung
     *  siehe GetPasswordSecret() - identisches Muster, hier live abgestürzt. */
    private function GetPriceApiToken(): string
    {
        return trim((string) $this->ReadAttributeStringSafe('PriceApiTokenSecret'));
    }

    /**
     * Einmalige Migration der alten EMS-Felder (bis 1.15.x: EmsModeVariable/-Value0..3,
     * EmsPowerVariable/-Fixed0..3) in das neue generische "Automations"-Format – rekonstruiert
     * bestehende Konfigurationen 1:1 als vier Automationszeilen (eine je Modus, je Zeile Zielvariable
     * 1 = alter EMS-Modus-Schalter, Zielvariable 2 = alte Leistungsvariable). Läuft nur einmal (Attribut
     * EmsAutomationsMigrated) und nur, wenn noch keine eigenen Automationen konfiguriert sind.
     *
     * @return bool true, wenn migriert wurde (Aufrufer sollte danach return; da ApplyChanges erneut
     *              angestoßen wird)
     */
    private function MigrateLegacyEmsConfig(): bool
    {
        if ($this->ReadAttributeBooleanSafe('EmsAutomationsMigrated')) {
            return false;
        }
        $this->WriteAttributeBoolean('EmsAutomationsMigrated', true);

        $current = json_decode($this->ReadPropertyStringSafe('Automations'), true);
        if (!empty($current)) {
            return false; // schon eigene Automationen konfiguriert -> nichts überschreiben
        }
        $modeVar = $this->ReadPropertyIntegerSafe('EmsModeVariable');
        if ($modeVar <= 0) {
            return false; // nichts zu migrieren
        }
        $powerVar = $this->ReadPropertyIntegerSafe('EmsPowerVariable');

        $rows = [];
        for ($m = 0; $m <= 3; $m++) {
            $fixed = $this->ReadPropertyIntegerSafe('EmsPowerFixed' . $m);
            $rows[] = [
                'Active'  => true,
                'Mode'    => $m,
                'Target1' => $modeVar,
                'Value1'  => (string) $this->ReadPropertyIntegerSafe('EmsModeValue' . $m),
                'Target2' => $powerVar,
                'Value2'  => $powerVar > 0 ? ($fixed >= 0 ? (string) $fixed : 'WALLBOX') : '',
            ];
        }

        $this->SendDebug(__FUNCTION__, 'Migriere alte EMS-Konfiguration nach Automations: ' . json_encode($rows), 0);
        IPS_SetProperty($this->InstanceID, 'Automations', json_encode($rows));
        IPS_ApplyChanges($this->InstanceID);
        return true;
    }

    /**
     * Einmalige Migration der alten "Automations"-Zeilen (bis 1.17.x: Active/Mode/Target1/Value1/
     * Target2/Value2, gültig für genau einen Grid-Reward-Modus) in das neue generische
     * "DataActions"-Regelwerk: jede Zeile wird zu einer Regel mit genau einer Bedingung
     * (GridRewardMode = Mode) und bis zu zwei Aktionen. So bleibt Dietmars bereits verifizierte
     * Konfiguration (Modus 0/1/3 -> Automatik+Fixwert, Modus 2 -> Stromeinkauf+WALLBOX) ohne manuelle
     * Neueingabe erhalten. Läuft nur einmal (Attribut DataActionsMigrated) und nur, wenn noch keine
     * eigenen DataActions konfiguriert sind.
     *
     * @return bool true, wenn migriert wurde (Aufrufer sollte danach return; da ApplyChanges erneut
     *              angestoßen wird)
     */
    private function MigrateAutomationsToDataActions(): bool
    {
        if ($this->ReadAttributeBooleanSafe('DataActionsMigrated')) {
            return false;
        }
        $this->WriteAttributeBoolean('DataActionsMigrated', true);

        $currentRules = json_decode($this->ReadPropertyStringSafe('DataActions'), true);
        if (!empty($currentRules)) {
            return false; // schon eigene DataActions konfiguriert -> nichts überschreiben
        }
        $oldRows = json_decode($this->ReadPropertyStringSafe('Automations'), true);
        if (!is_array($oldRows) || count($oldRows) === 0) {
            return false; // nichts zu migrieren
        }

        $newRules = [];
        foreach ($oldRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $actions = [];
            foreach (['Target1' => 'Value1', 'Target2' => 'Value2'] as $tKey => $vKey) {
                $target = (int) ($row[$tKey] ?? 0);
                if ($target <= 0) {
                    continue;
                }
                $value = (string) ($row[$vKey] ?? '');
                if ($value === '') {
                    continue;
                }
                $actions[] = ['Target' => $target, 'Action' => 'value', 'Value' => $value];
            }
            if (count($actions) === 0) {
                continue;
            }
            $mode = (string) (int) ($row['Mode'] ?? 0);
            $newRules[] = [
                'Active'     => (bool) ($row['Active'] ?? true),
                'Conditions' => [['Source' => 'GridRewardMode', 'Op' => 'eq', 'Compare' => $mode]],
                'Source'     => 'GridRewardMode',
                'Op'         => 'eq',
                'Compare'    => $mode,
                'Actions'    => $actions,
            ];
        }
        if (count($newRules) === 0) {
            return false;
        }

        $this->SendDebug(__FUNCTION__, 'Migriere alte Automations nach DataActions: ' . json_encode($newRules), 0);
        IPS_SetProperty($this->InstanceID, 'DataActions', json_encode($newRules));
        IPS_ApplyChanges($this->InstanceID);
        return true;
    }

    /**
     * Umfassender EMS-Modus aus Grid-Reward-Status + Ladezustand:
     *   0 = Normal (kein Einsatz, Auto lädt nicht)
     *   1 = Auto lädt, kein Reward (Smart-Charge / Zwangsbeladen / Freigabe) -> Strom aus Netz
     *   2 = Grid Reward Laden (excess) -> aus Netz, zusätzlich Batterie aus Netz laden, nie entladen
     *   3 = Grid Reward Drosselung (shortage) -> Auto aus, Haus aus Batterie/PV, Netzbezug minimieren
     */
    private function DetermineMode(bool $delivering, string $reason, bool $charging): int
    {
        if ($delivering) {
            return strpos(strtolower($reason), 'shortage') !== false ? 3 : 2;
        }
        return $charging ? 1 : 0;
    }

    public function EnergyTick(): void
    {
        $this->EnergyStep();
    }

    /**
     * Ein Energie-Schritt: bei vorhandenen Zählern reset-fest aus diesen, sonst per Integration.
     * Gezählt wird nur bei aktivem Einsatz (EventActive); die Basis wird immer fortgeschrieben.
     */
    private function EnergyStep(): void
    {
        if ($this->HasEnergyCounters()) {
            $delta = $this->AccumulateEnergyCounters();
            if ($delta > 0 && $this->ReadAttributeBooleanSafe('EventActive')) {
                $this->AddEnergy($delta);
            }
        } else {
            $this->IntegrateEnergy();
        }
        $this->UpdateKPI();
    }

    private function HasEnergyCounters(): bool
    {
        foreach ($this->GetWallboxRows() as $r) {
            $eid = (int) ($r['EnergyID'] ?? 0);
            if ($eid > 0 && IPS_VariableExists($eid)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Liefert die Energie-Zunahme (kWh) über alle Wallbox-Energiezähler seit dem letzten Aufruf.
     * Reset-fest: springt ein Zähler zurück (neuer Ladezyklus), wird der neue Wert als Delta gewertet.
     * Aktualisiert die gespeicherten Zählerstände immer (auch außerhalb eines Einsatzes).
     */
    private function AccumulateEnergyCounters(): float
    {
        $old = json_decode($this->ReadAttributeStringSafe('EnergyLast'), true);
        if (!is_array($old)) {
            $old = [];
        }
        $new = [];
        $total = 0.0;

        foreach ($this->GetWallboxRows() as $r) {
            $eid = (int) ($r['EnergyID'] ?? 0);
            if ($eid <= 0 || !IPS_VariableExists($eid)) {
                continue;
            }
            $key = (string) $eid;
            $cur = (float) GetValue($eid);
            if (array_key_exists($key, $old)) {
                $last = (float) $old[$key];
                $total += ($cur >= $last) ? ($cur - $last) : $cur; // Rücksprung = neuer Zyklus
            }
            $new[$key] = $cur; // nur aktuelle Zähler behalten (entfernt automatisch alte)
        }

        $this->WriteAttributeString('EnergyLast', json_encode($new));
        return $total;
    }

    private function IntegrateEnergy(): void
    {
        $now = microtime(true);
        $lastTs = $this->ReadAttributeFloatSafe('LastEnergyTs');
        $lastPower = $this->ReadAttributeFloatSafe('LastPower');

        if ($this->ReadAttributeBooleanSafe('EventActive') && $lastTs > 0 && $lastPower > 0) {
            $dt = $now - $lastTs;
            if ($dt > 0 && $dt < 7200) { // Plausibilität: keine Riesensprünge (z.B. nach Downtime)
                $kwh = $lastPower * $dt / 3600.0 / 1000.0; // W·s -> kWh
                if ($kwh > 0) {
                    $this->AddEnergy($kwh);
                }
            }
        }

        $this->WriteAttributeFloat('LastEnergyTs', $now);
        $this->WriteAttributeFloat('LastPower', (float) $this->GetValueSafe('WallboxPowerTotal'));
    }

    private function AddEnergy(float $kwh): void
    {
        $day = date('Y-m-d');
        $month = date('Y-m');
        if ($this->ReadAttributeStringSafe('EnergyDayMarker') !== $day) {
            $this->SetValueIfExists('GridRewardEnergyToday', 0.0);
            $this->WriteAttributeString('EnergyDayMarker', $day);
        }
        if ($this->ReadAttributeStringSafe('EnergyMonthMarker') !== $month) {
            $this->SetValueIfExists('GridRewardEnergyMonth', 0.0);
            $this->WriteAttributeString('EnergyMonthMarker', $month);
        }

        $this->SetValueIfExists('GridRewardEnergyEvent', (float) $this->GetValueSafe('GridRewardEnergyEvent') + $kwh);
        $this->SetValueIfExists('GridRewardEnergyToday', (float) $this->GetValueSafe('GridRewardEnergyToday') + $kwh);
        $this->SetValueIfExists('GridRewardEnergyMonth', (float) $this->GetValueSafe('GridRewardEnergyMonth') + $kwh);
        $this->SetValueIfExists('GridRewardEnergyTotal', (float) $this->GetValueSafe('GridRewardEnergyTotal') + $kwh);
    }

    private function FormatDuration(int $seconds): string
    {
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;
        if ($h > 0) {
            return sprintf('%d h %02d min', $h, $m);
        }
        if ($m > 0) {
            return sprintf('%d min %02d s', $m, $s);
        }
        return $s . ' s';
    }

    private function UpdateKPI(): void
    {
        $energyMonth = (float) $this->GetValueSafe('GridRewardEnergyMonth');
        $reward = (float) $this->GetValueSafe('RewardCurrentMonth');
        $rate = $energyMonth > 0.01 ? $reward / $energyMonth : 0.0;
        $this->SetValueIfExists('GridRewardEffectiveRate', $rate);
    }

    private function StartGridRewardEvent(): void
    {
        $this->WriteAttributeBoolean('EventActive', true);
        $this->SetValueIfExists('GridRewardEnergyEvent', 0.0);
        $this->SetValueIfExists('LastEventStart', time());
        // Basis neu setzen, damit nichts vor dem Einsatz mitgezählt wird
        if ($this->HasEnergyCounters()) {
            $this->AccumulateEnergyCounters(); // Zählerstände als Basis merken (nicht zählen)
        } else {
            $this->WriteAttributeFloat('LastEnergyTs', microtime(true));
            $this->WriteAttributeFloat('LastPower', (float) $this->GetValueSafe('WallboxPowerTotal'));
        }
        $this->SetTimerInterval('EnergyTick', 30000);
        $this->SendDebug(__FUNCTION__, 'Grid-Reward-Einsatz (Laden aus Netz) gestartet', 0);
    }

    private function EndGridRewardEvent(): void
    {
        // letzten Abschnitt verbuchen (EventActive noch true), danach Einsatz schließen
        if ($this->HasEnergyCounters()) {
            $delta = $this->AccumulateEnergyCounters();
            if ($delta > 0) {
                $this->AddEnergy($delta);
            }
        } else {
            $this->IntegrateEnergy();
        }
        $this->WriteAttributeBoolean('EventActive', false);
        $this->SetTimerInterval('EnergyTick', 0);
        $end = time();
        $start = (int) $this->GetValueSafe('LastEventStart');
        $this->SetValueIfExists('LastEventEnd', $end);
        $this->SetValueIfExists('LastEventDuration', $this->FormatDuration($start > 0 ? max(0, $end - $start) : 0));
        $this->SetValueIfExists('LastEventEnergy', (float) $this->GetValueSafe('GridRewardEnergyEvent'));
        $this->SendDebug(__FUNCTION__, 'Grid-Reward-Einsatz beendet', 0);
    }

    // ---------------------------------------------------------------------
    // Watchdog / Relogin (analog TibberV2)
    // ---------------------------------------------------------------------

    public function StartWatchdog(): void
    {
        $this->SendDebug(__FUNCTION__, 'Keine Daten empfangen – starte Relogin-Sequenz', 0);
        $this->ReloginSequence();
    }

    public function ReloginSequence(): void
    {
        if (!$this->GridRewardsEnabled()) {
            return;
        }
        if ($this->GetTimerInterval('ReloginSequence') > 0) {
            // zweiter Aufruf → tatsächlich neu verbinden
            $this->SetTimerInterval('ReloginSequence', 0);
            $this->EnsureToken();
            $this->UpdateConfigurationForParent();
            // Schlägt das Neuverbinden fehl, kommt weder eine 'next'-Nachricht noch ein Statuswechsel -
            // der Wächter wird deshalb auch hier scharf gestellt und versucht es später erneut.
            $this->SetTimerInterval('StartWatchdog', self::WATCHDOG_CONNECT_MS);
        } else {
            $this->SetTimerInterval('StartWatchdog', 0);
            $random = rand(60, 120);
            $this->SetTimerInterval('ReloginSequence', $random * 1000);
            $this->SendDebug(__FUNCTION__, 'Relogin in ' . $random . ' s', 0);
        }
    }

    // ---------------------------------------------------------------------
    // Neuverbinden im Fehlerstatus (SUITE.md Stolperstein 27)
    // ---------------------------------------------------------------------

    /** WebSocket-Client dieser Instanz steht im Fehlerstatus (>= IS_EBASE), obwohl das Modul aktiv ist. */
    private function ParentInError(): bool
    {
        if (!$this->GridRewardsEnabled()) {
            return false;
        }
        $parentId = (int) (@IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0);
        return $parentId > 0 && IPS_InstanceExists($parentId)
            && (int) (IPS_GetInstance($parentId)['InstanceStatus'] ?? 0) >= IS_EBASE;
    }

    /** Wartezeit vor dem n-ten Versuch: 5, 10, 20 ... s, höchstens 5 min. */
    private function ReconnectDelay(int $attempt): int
    {
        return (int) min(self::RECONNECT_MAX_SECONDS, self::RECONNECT_FIRST_SECONDS * (2 ** min(max($attempt, 1) - 1, 10)));
    }

    /** Nächsten Versuch planen; nur der erste nach einem Abbruch wird gemeldet. */
    private function ReconnectPlan(): void
    {
        if (!$this->GridRewardsEnabled()) {
            return;
        }
        $n = $this->ReadAttributeIntegerSafe('WsFehler') + 1;
        $this->WriteAttributeInteger('WsFehler', $n);
        if ($n === 1) {
            $this->LogMessage($this->Translate('Connection to Tibber lost - reconnecting automatically (further attempts are not logged).'), KL_WARNING);
        }
        $this->SetTimerInterval('WsReconnect', $this->ReconnectDelay($n) * 1000);
    }

    /** Verbindung steht wieder: Zähler zurück, nach Versuchen einmal melden. */
    private function ReconnectSucceeded(): void
    {
        $this->SetTimerInterval('WsReconnect', 0);
        $n = $this->ReadAttributeIntegerSafe('WsFehler');
        if ($n > 0) {
            $this->WriteAttributeInteger('WsFehler', 0);
            $this->LogMessage(sprintf($this->Translate('Connection to Tibber restored after %d attempt(s).'), $n), KL_MESSAGE);
        }
    }

    /** Takt-Timer: steht der Client im Fehlerstatus, aus und wieder an schalten (frischer Zugangsschlüssel). */
    public function WsReconnect(): void
    {
        if (!$this->ParentInError()) {
            $this->SetTimerInterval('WsReconnect', 0);
            return;
        }
        $parentId = (int) @IPS_GetInstance($this->InstanceID)['ConnectionID'];
        $this->EnsureToken();
        $config = $this->GetConfigurationForParent();
        $script = 'IPS_SetProperty(' . $parentId . ', "Active", false);' . PHP_EOL
            . 'IPS_ApplyChanges(' . $parentId . ');' . PHP_EOL
            . 'IPS_SetConfiguration(' . $parentId . ', \'' . $config . '\');' . PHP_EOL
            . 'IPS_ApplyChanges(' . $parentId . ');';
        $this->SendDebug(__FUNCTION__, 'Client im Fehlerstatus - aus und wieder an (Versuch ' . $this->ReadAttributeIntegerSafe('WsFehler') . ')', 0);
        IPS_RunScriptText($script);
        // Rückfall: bleibt der Client im Fehlerstatus ohne neuen Statuswechsel, kommt der Takt erneut.
        $this->SetTimerInterval('WsReconnect', $this->ReconnectDelay(max(1, $this->ReadAttributeIntegerSafe('WsFehler'))) * 1000);
    }

    // ---------------------------------------------------------------------
    // HTTP-Helfer
    // ---------------------------------------------------------------------

    /**
     * @return array|null dekodierte JSON-Antwort oder null bei Fehler
     */
    protected function HttpPost(string $url, string $body, bool $auth, ?string $token = null): ?array
    {
        $this->lastHttpError = '';
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($auth) {
            $headers[] = 'Authorization: Bearer ' . ($token ?? $this->ReadAttributeStringSafe('JWT'));
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);

        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($resp === false) {
            $this->lastHttpError = 'cURL: ' . $err;
            $this->SendDebug(__FUNCTION__, 'cURL-Fehler: ' . $err, 0);
            return null;
        }
        if ($code >= 400) {
            $this->lastHttpError = 'HTTP ' . $code;
            $this->SendDebug(__FUNCTION__, 'HTTP ' . $code . ': ' . substr((string) $resp, 0, 500), 0);
            return null;
        }

        $json = json_decode((string) $resp, true);
        return is_array($json) ? $json : null;
    }

    // ---------------------------------------------------------------------
    // Weitere Stromanbieter (seit 2.15.0): Octopus Energy Deutschland und Ostrom
    //
    // Tibber bleibt der bisherige Betrieb. Bei einem anderen Anbieter entfallen Grid Rewards, Tarifzerlegung
    // und Wallbox-Teil; geliefert werden die Preiskurve (GetPriceCurve), bei Octopus zusätzlich die geplanten
    // Ladeabschnitte von Intelligent Octopus (GetActiveControls/GetFlexDevices). Zugangsdaten: Anmeldefenster,
    // gespeichert nur als Attribut (SUITE.md 9l), nie in einer Eigenschaft.
    // ---------------------------------------------------------------------

    /** Gewählter Anbieter; bei leerem oder unbekanntem Wert 'tibber' (der bisherige Betrieb). */
    private function ActiveProvider(): string
    {
        $p = $this->ReadPropertyStringSafe('Provider');
        return in_array($p, self::PROVIDERS, true) ? $p : 'tibber';
    }

    /** Grid Rewards laufen nur mit Tibber UND gesetztem Häkchen "Aktiv". */
    private function GridRewardsEnabled(): bool
    {
        return $this->ActiveProvider() === 'tibber' && (bool) $this->ReadPropertyBoolean('Active');
    }

    /** Anzeigename des gewählten Anbieters. */
    private function ProviderName(): string
    {
        switch ($this->ActiveProvider()) {
            case 'octopus':
                return 'Octopus Energy';
            case 'ostrom':
                return 'Ostrom';
            default:
                return 'Tibber';
        }
    }

    /**
     * HTTP-Anfrage für die weiteren Anbieter. Protokolliert nie Köpfe oder Inhalt (Zugangsdaten, Token).
     *
     * @return array{status:int,body:string,error:string} status 0 = keine Verbindung
     */
    protected function ProviderHttp(string $method, string $url, array $headers, ?string $body): array
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp === false) {
            $this->SendDebug('ProviderHttp', 'cURL-Fehler: ' . $err, 0);
            return ['status' => 0, 'body' => '', 'error' => 'cURL: ' . $err];
        }
        $this->SendDebug('ProviderHttp', $method . ' -> HTTP ' . $code, 0);
        return ['status' => $code, 'body' => (string) $resp, 'error' => ''];
    }

    private function OctopusClient(): OctopusDE
    {
        return new OctopusDE(function (string $m, string $u, array $h, ?string $b): array {
            return $this->ProviderHttp($m, $u, $h, $b);
        });
    }

    private function OstromClient(): OstromDE
    {
        return new OstromDE(function (string $m, string $u, array $h, ?string $b): array {
            return $this->ProviderHttp($m, $u, $h, $b);
        });
    }

    private function ProviderSession(): array
    {
        $s = json_decode($this->ReadAttributeStringSafe('ProviderSession'), true);
        return is_array($s) ? $s : [];
    }

    /**
     * Anmeldung beim Anbieter. Bei einer abgelehnten AUTOMATISCHEN Anmeldung (Passwort geändert) wird nicht
     * weiter automatisch angemeldet - wiederholte Fehlversuche können das Konto sperren. Netzfehler und
     * Ansturm dürfen wiederholt werden. Eine manuelle Anmeldung (Anmeldefenster) berührt den Zustand nur bei Erfolg.
     *
     * @return array{ok:bool,error:string}
     */
    private function ProviderSignIn(string $user, string $secret, bool $manual): array
    {
        if ($user === '' || $secret === '') {
            return ['ok' => false, 'error' => $this->Translate('No credentials entered.')];
        }
        if (!$manual && $this->ReadAttributeBooleanSafe('ProviderLoginBlocked')) {
            return ['ok' => false, 'error' => $this->ReadAttributeStringSafe('ProviderError')];
        }
        $now = time();
        $res = $this->ActiveProvider() === 'octopus'
            ? $this->OctopusClient()->Login($user, $secret, $now)
            : $this->OstromClient()->Login($user, $secret, $now);
        if ($res['ok']) {
            $this->WriteAttributeString('ProviderSession', json_encode(['token' => $res['token'], 'exp' => $res['exp']]));
            $this->WriteAttributeBoolean('ProviderLoginBlocked', false);
            return ['ok' => true, 'error' => ''];
        }
        if (!$manual) {
            // nur wiederholbare Fehler (Netz, Ansturm, Serverfehler) dürfen weiter automatisch versucht werden
            if (!in_array($res['code'], ['NETWORK', 'RATE_LIMIT', 'HTTP', 'FORMAT', OctopusDE::ERR_RATE_LIMIT], true)) {
                $this->WriteAttributeBoolean('ProviderLoginBlocked', true);
            }
            $this->ProviderSetError(sprintf($this->Translate('Login failed: %s'), $res['error']));
        }
        return ['ok' => false, 'error' => $res['error']];
    }

    /** Gültiges Token für Anfragen; meldet bei Ablauf selbst neu an. '' wenn das nicht möglich ist. */
    private function ProviderToken(bool $renew = false): string
    {
        $s = $this->ProviderSession();
        if (!$renew && ($s['token'] ?? '') !== '' && (int) ($s['exp'] ?? 0) - time() > 300) {
            return (string) $s['token'];
        }
        $r = $this->ProviderSignIn($this->ReadAttributeStringSafe('ProviderUser'), $this->ReadAttributeStringSafe('ProviderSecret'), false);
        return $r['ok'] ? (string) ($this->ProviderSession()['token'] ?? '') : '';
    }

    /**
     * Führt eine Anfrage mit Token aus. Ist das Token abgelaufen oder abgelehnt, wird einmal neu angemeldet und
     * wiederholt.
     *
     * @param callable $do function(string $token): array mit mindestens 'ok', 'error', 'code'
     */
    private function ProviderCall(callable $do): array
    {
        $token = $this->ProviderToken();
        if ($token === '') {
            $err = $this->ReadAttributeStringSafe('ProviderError');
            return ['ok' => false, 'error' => $err !== '' ? $err : $this->Translate('Not signed in.'), 'code' => 'AUTH'];
        }
        $r = $do($token);
        if (!$r['ok'] && in_array($r['code'] ?? '', [OctopusDE::ERR_TOKEN_EXPIRED, 'AUTH'], true)) {
            $token = $this->ProviderToken(true);
            if ($token !== '') {
                $r = $do($token);
            }
        }
        return $r;
    }

    /** Merkt den letzten Fehler (Klartext, '' = in Ordnung); meldet im Protokoll nur Wechsel, nicht jede Wiederholung. */
    private function ProviderSetError(string $error): void
    {
        $old = $this->ReadAttributeStringSafe('ProviderError');
        if ($error === $old) {
            return;
        }
        $this->WriteAttributeString('ProviderError', $error);
        if ($error !== '') {
            $this->LogMessage($error, KL_WARNING);
        } else {
            $this->LogMessage(sprintf($this->Translate('Connection to %s works again.'), $this->ProviderName()), KL_MESSAGE);
        }
    }

    /** Konto bzw. Vertrag, für den abgefragt wird: eigene Wahl, sonst das einzige vorhandene, sonst '0'. */
    private function EffectiveProviderAccount(): string
    {
        $list = json_decode($this->ReadAttributeStringSafe('ProviderAccounts'), true);
        $ids = [];
        foreach (is_array($list) ? $list : [] as $a) {
            if (is_array($a) && isset($a['id'])) {
                $ids[] = (string) $a['id'];
            }
        }
        $own = $this->ReadPropertyStringSafe('ProviderAccount');
        if ($own !== '' && $own !== '0' && (count($ids) === 0 || in_array($own, $ids, true))) {
            return $own;
        }
        return count($ids) === 1 ? $ids[0] : '0';
    }

    /** Postleitzahl des gewählten Vertrags (Ostrom braucht sie für Steuern und Abgaben). */
    private function ProviderZip(string $account): string
    {
        foreach ((array) json_decode($this->ReadAttributeStringSafe('ProviderAccounts'), true) as $a) {
            if (is_array($a) && (string) ($a['id'] ?? '') === $account) {
                return (string) ($a['zip'] ?? '');
            }
        }
        return '';
    }

    /** Konten bzw. Verträge des Zugangs laden und merken. */
    private function ProviderDiscover(): bool
    {
        $p = $this->ActiveProvider();
        $r = $this->ProviderCall(function (string $t) use ($p): array {
            return $p === 'octopus' ? $this->OctopusClient()->Accounts($t) : $this->OstromClient()->Contracts($t);
        });
        if (!$r['ok']) {
            $this->ProviderSetError(sprintf($this->Translate('Loading the accounts failed: %s'), $r['error']));
            return false;
        }
        $list = $this->ProviderAccountList($p, $r);
        $this->WriteAttributeString('ProviderAccounts', json_encode($list));
        if (count($list) === 0) {
            $this->ProviderSetError($this->Translate('The access works, but no account or contract was found.'));
            return false;
        }
        $this->ProviderSetError('');
        return true;
    }

    /** Antwort mit Konten (Octopus) bzw. Verträgen (Ostrom) als [['id', 'label', 'zip'], …]. */
    private function ProviderAccountList(string $provider, array $r): array
    {
        $list = [];
        foreach ($provider === 'octopus' ? $r['accounts'] : $r['contracts'] as $a) {
            if ($provider === 'octopus') {
                $list[] = ['id' => $a['number'], 'label' => $a['number'] . ($a['status'] !== '' ? ' (' . $a['status'] . ')' : ''), 'zip' => ''];
            } else {
                $list[] = ['id' => $a['id'], 'label' => trim($a['id'] . ' · ' . $a['product'] . ' · ' . trim($a['zip'] . ' ' . $a['city'])), 'zip' => $a['zip']];
            }
        }
        return $list;
    }

    /**
     * Bringt Status, Timer und Preiskurve eines anderen Anbieters als Tibber auf den Stand der Einstellungen.
     * Setzt keine Eigenschaft und ruft kein ApplyChanges auf (SUITE.md 9l): Timer und Status setzt diese
     * Funktion selbst.
     */
    private function ProviderApplyState(): void
    {
        $p = $this->ActiveProvider();
        if ($p === 'tibber') {
            return;
        }
        $stop = function (): void {
            $this->SetTimerInterval('PriceRefresh', 0);
            $this->SetTimerInterval('PriceTick', 0);
            $this->SetTimerInterval('ProviderDispatch', 0);
        };
        if ($this->ReadAttributeStringSafe('ProviderUser') === '') {
            $stop();
            $this->SetStatus(201); // nicht angemeldet
            return;
        }
        if ($this->ReadAttributeBooleanSafe('ProviderLoginBlocked')) {
            $stop();
            $this->SetStatus(210); // Anmeldung abgelehnt - erst nach neuer Anmeldung wieder versuchen
            return;
        }
        $this->SetTimerInterval('PriceRefresh', 20 * 60 * 1000); // auch nach einem Fehlschlag später erneut versuchen
        $accounts = json_decode($this->ReadAttributeStringSafe('ProviderAccounts'), true);
        if ((!is_array($accounts) || count($accounts) === 0) && !$this->ProviderDiscover()) {
            $this->SetStatus($this->ReadAttributeBooleanSafe('ProviderLoginBlocked') ? 210 : 211);
            return;
        }
        if ($this->EffectiveProviderAccount() === '0') {
            $this->SetTimerInterval('PriceTick', 0);
            $this->SetTimerInterval('ProviderDispatch', 0);
            $this->SetStatus(202); // mehrere Konten, keins gewählt
            return;
        }
        $ok = $this->FetchProviderPriceCurve();
        if ($p === 'octopus') {
            $this->RefreshProviderDispatches();
            $this->SetTimerInterval('ProviderDispatch', self::PROVIDER_DISPATCH_MS);
        } else {
            $this->SetTimerInterval('ProviderDispatch', 0);
        }
        $this->SetStatus($ok ? 102 : ($this->ReadAttributeBooleanSafe('ProviderLoginBlocked') ? 210 : 211));
    }

    /**
     * Preiskurve eines anderen Anbieters als Tibber abfragen und wie die von Tibber zwischenspeichern.
     * Octopus liefert den Endpreis (brutto) aus dem Vertrag, Ostrom Börsenpreis plus Steuern und Abgaben.
     */
    private function FetchProviderPriceCurve(): bool
    {
        $p = $this->ActiveProvider();
        $account = $this->EffectiveProviderAccount();
        if ($p === 'tibber' || $account === '0') {
            return false;
        }
        $now = time();
        $slots = [];
        $used = '';
        $fallback = false;

        if ($p === 'octopus') {
            $r = $this->ProviderCall(function (string $t) use ($account, $now): array {
                return $this->OctopusClient()->PriceSlots($t, $account, $now);
            });
            if (!$r['ok']) {
                $this->ProviderSetError(sprintf($this->Translate('Loading the prices failed: %s'), $r['error']));
                return false;
            }
            $info = json_decode($this->ReadAttributeStringSafe('ProviderInfo'), true);
            $info = is_array($info) ? $info : [];
            $info['product'] = $r['product'];
            $info['dynamic'] = $r['dynamic'];
            $this->WriteAttributeString('ProviderInfo', json_encode($info));
            $slots = $r['slots'];
        } else {
            $zip = $this->ProviderZip($account);
            $pref = $this->ReadPropertyStringSafe('PriceResolution');
            $attempts = ($pref === 'hourly') ? ['HOUR'] : (($pref === 'quarter') ? ['QUARTER_HOUR'] : ['QUARTER_HOUR', 'HOUR']);
            $r = ['ok' => false, 'error' => '?', 'code' => ''];
            foreach ($attempts as $resolution) {
                $r = $this->ProviderCall(function (string $t) use ($zip, $resolution, $now): array {
                    return $this->OstromClient()->PriceSlots($t, $zip, $resolution, $now);
                });
                if ($r['ok']) {
                    $slots = $r['slots'];
                    $used = ($resolution === 'HOUR') ? 'stündlich' : 'viertelstündlich';
                    $fallback = ($pref !== 'hourly' && $resolution === 'HOUR');
                    break;
                }
                if (in_array($r['code'] ?? '', ['NETWORK', 'AUTH', 'RATE_LIMIT'], true)) {
                    break; // ein Ausweichen auf Stunden hilft hier nicht
                }
            }
            if (!$r['ok']) {
                $this->ProviderSetError(sprintf($this->Translate('Loading the prices failed: %s'), $r['error']));
                return false;
            }
        }
        $this->ProviderSetError('');
        return $this->StorePriceSlots($slots, $used, $fallback);
    }

    /** Geplante Ladeabschnitte aller Geräte (Intelligent Octopus) abfragen und merken. */
    private function RefreshProviderDispatches(): void
    {
        $account = $this->EffectiveProviderAccount();
        if ($this->ActiveProvider() !== 'octopus' || $account === '0') {
            return;
        }
        $info = json_decode($this->ReadAttributeStringSafe('ProviderInfo'), true);
        $info = is_array($info) ? $info : [];
        $now = time();
        if (!isset($info['devices']) || $now - (int) ($info['devicesAt'] ?? 0) > 6 * 3600) {
            $r = $this->ProviderCall(function (string $t) use ($account): array {
                return $this->OctopusClient()->Devices($t, $account);
            });
            if (!$r['ok']) {
                $this->SendDebug(__FUNCTION__, 'Geräteliste nicht geladen: ' . $r['error'], 0);
                return; // vorhandene Daten bleiben
            }
            $info['devices'] = $r['devices'];
            $info['devicesAt'] = $now;
        }
        $old = [];
        foreach ((array) json_decode($this->ReadAttributeStringSafe('ProviderDispatches'), true) as $d) {
            if (is_array($d) && isset($d['deviceId'])) {
                $old[(string) $d['deviceId']][] = $d;
            }
        }
        $all = [];
        foreach ($info['devices'] as $device) {
            $id = (string) $device['id'];
            $r = $this->ProviderCall(function (string $t) use ($id): array {
                return $this->OctopusClient()->Dispatches($t, $id);
            });
            if (!$r['ok']) { // z. B. vorübergehender Fehler: die bisherigen Abschnitte dieses Geräts bleiben
                $this->SendDebug(__FUNCTION__, 'Einsatzplan nicht geladen: ' . $r['error'], 0);
                foreach ($old[$id] ?? [] as $d) {
                    $all[] = $d;
                }
                continue;
            }
            foreach ($r['dispatches'] as $d) {
                $all[] = ['deviceId' => $id] + $d;
            }
        }
        $info['flexAt'] = $now;
        $this->WriteAttributeString('ProviderInfo', json_encode($info));
        $this->WriteAttributeString('ProviderDispatches', json_encode($all));
    }

    /** Timer-Callback: geplante Ladeabschnitte neu abfragen (Intelligent Octopus). */
    public function ProviderDispatchRefresh(): void
    {
        $this->RefreshProviderDispatches();
    }

    /** Gerät aus der gemerkten Liste (leer, wenn unbekannt). */
    private function ProviderDevice(string $id): array
    {
        $info = json_decode($this->ReadAttributeStringSafe('ProviderInfo'), true);
        foreach (is_array($info['devices'] ?? null) ? $info['devices'] : [] as $d) {
            if ((string) ($d['id'] ?? '') === $id) {
                return $d;
            }
        }
        return [];
    }

    /** Läuft für das Gerät gerade ein geplanter Ladeabschnitt? Liefert ihn oder null. */
    private function ProviderCurrentDispatch(string $deviceId, int $now): ?array
    {
        foreach ((array) json_decode($this->ReadAttributeStringSafe('ProviderDispatches'), true) as $d) {
            if (is_array($d) && (string) ($d['deviceId'] ?? '') === $deviceId && (int) $d['start'] <= $now && $now < (int) $d['end']) {
                return $d;
            }
        }
        return null;
    }

    /** GetActiveControls() für Intelligent Octopus: Geräte mit gerade laufendem geplantem Ladeabschnitt. */
    private function ProviderActiveControls(): array
    {
        if ($this->ActiveProvider() !== 'octopus') {
            return [];
        }
        $now = time();
        $valid = ((int) (@IPS_GetInstance($this->InstanceID)['InstanceStatus'] ?? 0)) === 102;
        $out = [];
        $info = json_decode($this->ReadAttributeStringSafe('ProviderInfo'), true);
        foreach (is_array($info['devices'] ?? null) ? $info['devices'] : [] as $device) {
            $d = $this->ProviderCurrentDispatch((string) $device['id'], $now);
            if ($d === null) {
                continue;
            }
            $out[] = [
                'contractVersion' => self::CONTRACT_ACTIVECONTROLS,
                'contractType'    => self::CONTRACT_TYPE_FLEX,
                'provider'        => 'octopus',
                'type'            => (string) $device['type'],
                'deviceId'        => (string) $device['id'],
                'name'            => (string) ($device['name'] !== '' ? $device['name'] : ($device['provider'] ?? '?')),
                'make'            => (string) ($device['provider'] ?? ''),
                'managedBy'       => 'octopus',
                'reason'          => 'Intelligent Octopus: Laden geplant von ' . date('H:i', (int) $d['start']) . ' bis ' . date('H:i', (int) $d['end']),
                'since'           => (int) $d['start'],
                'valid'           => $valid,
            ];
        }
        return $out;
    }

    /** GetFlexDevices() für Intelligent Octopus: alle Geräte des Kontos mit dem Zustand "plant gerade" oder "verfügbar". */
    private function ProviderFlexDevices(): array
    {
        if ($this->ActiveProvider() !== 'octopus') {
            return [];
        }
        $info = json_decode($this->ReadAttributeStringSafe('ProviderInfo'), true);
        $updatedAt = (int) ($info['flexAt'] ?? 0);
        $now = time();
        $out = [];
        foreach (is_array($info['devices'] ?? null) ? $info['devices'] : [] as $device) {
            $d = $this->ProviderCurrentDispatch((string) $device['id'], $now);
            $entry = [
                'contractVersion'        => self::CONTRACT_FLEXDEVICES,
                'contractType'           => self::CONTRACT_TYPE_FLEX,
                'provider'               => 'octopus',
                'type'                   => (string) $device['type'],
                'deviceId'               => (string) $device['id'],
                'name'                   => (string) ($device['name'] !== '' ? $device['name'] : ($device['provider'] ?? '?')),
                'make'                   => (string) ($device['provider'] ?? ''),
                'isPluggedIn'            => null,
                'isSmartChargingEnabled' => null,
                'isSmartModeEnabled'     => null,
                'state'                  => $d !== null ? 'delivering' : 'available',
                'stateReason'            => $d !== null ? (string) $d['type'] : '',
            ];
            if ($updatedAt > 0) {
                $entry['updatedAt'] = $updatedAt;
            }
            $out[] = $entry;
        }
        return $out;
    }

    // ---------------------------------------------------------------------
    // Anbieter: Formular und Schaltflächen
    // ---------------------------------------------------------------------

    /** Statuszeile des Anbieter-Panels. */
    private function ProviderStatusText(): string
    {
        if ($this->ActiveProvider() === 'tibber') {
            return $this->Translate('ℹ️ Tibber is set up with the fields below.');
        }
        if ($this->ReadAttributeStringSafe('ProviderUser') === '') {
            return sprintf($this->Translate('ℹ️ Not signed in. Click “Sign in” and enter your %s access.'), $this->ProviderName());
        }
        $error = $this->ReadAttributeStringSafe('ProviderError');
        if ($error !== '') {
            return '⚠️ ' . $error;
        }
        $account = $this->EffectiveProviderAccount();
        if ($account === '0') {
            return $this->Translate('⚠️ Several accounts found, none selected - please choose one below, otherwise there is no price curve.');
        }
        $cache = json_decode($this->ReadAttributeStringSafe('PriceCache'), true);
        $count = is_array($cache['slots'] ?? null) ? count($cache['slots']) : 0;
        $at = is_array($cache) ? (int) ($cache['fetchedAt'] ?? 0) : 0;
        $info = json_decode($this->ReadAttributeStringSafe('ProviderInfo'), true);
        $product = is_array($info) ? (string) ($info['product'] ?? '') : '';
        return sprintf(
            $this->Translate('✅ Signed in · %s%s · %d price slots%s'),
            $account,
            $product !== '' ? ' · ' . $product : '',
            $count,
            $at > 0 ? ' · ' . date('H:i', $at) : ''
        );
    }

    /** Auswahl der Konten/Verträge im Formular. */
    private function ProviderAccountOptions(): array
    {
        $options = [['caption' => $this->Translate('Automatic (the only account)'), 'value' => '0']];
        foreach ((array) json_decode($this->ReadAttributeStringSafe('ProviderAccounts'), true) as $a) {
            if (is_array($a) && isset($a['id'])) {
                $options[] = ['caption' => (string) ($a['label'] ?? $a['id']), 'value' => (string) $a['id']];
            }
        }
        return $options;
    }

    /** Beschriftung der Felder im Anmeldefenster je Anbieter. */
    private function ProviderLoginLabels(string $provider): array
    {
        if ($provider === 'ostrom') {
            return [
                'hint'   => $this->Translate('Enter the client ID and client secret of a “Production Client” from the Ostrom developer portal (developer.ostrom-api.io; sign in there with your Ostrom app access). The secret is stored only inside this instance and is not shown again.'),
                'user'   => $this->Translate('Client ID'),
                'secret' => $this->Translate('Client secret'),
            ];
        }
        return [
            'hint'   => $this->Translate('Enter the email address and password of your Octopus Energy account. The password is stored only inside this instance and is not shown again.'),
            'user'   => $this->Translate('Email'),
            'secret' => $this->Translate('Password'),
        ];
    }

    /**
     * Sichtbarkeit der Formularelemente je Anbieter: name => sichtbar. Vom Nutzer ausgeblendete Fachpanels
     * bleiben ausgeblendet.
     */
    private function ProviderFormVisibility(string $provider): array
    {
        $tibber = ($provider === 'tibber');
        $layout = $this->FormLayout(self::FORM_PANELS);
        $vis = [];
        foreach (self::TIBBER_ONLY_ELEMENTS as $name) {
            $vis[$name] = $tibber && !(isset($layout[$name]) && $layout[$name]['open'] === 'hidden');
        }
        [, $hideHome] = $this->PriceHomeFieldState();
        $vis['PriceHomeID'] = $vis['PriceHomeID'] && !$hideHome;
        $vis['PanelProvider'] = !$tibber;
        $vis['PriceResolution'] = $provider !== 'octopus';
        $vis['PriceResolutionHint'] = $provider !== 'octopus';
        return $vis;
    }

    /** Setzt 'visible' an allen Elementen mit den genannten Namen (rekursiv durch Panels und Zeilen). */
    private function PatchVisibility(array &$elements, array $vis): void
    {
        foreach ($elements as &$el) {
            if (!is_array($el)) {
                continue;
            }
            if (isset($el['name'], $vis[$el['name']])) {
                $el['visible'] = $vis[$el['name']];
            }
            foreach (['items', 'popup'] as $child) {
                if (isset($el[$child]) && is_array($el[$child])) {
                    if ($child === 'popup' && isset($el['popup']['items'])) {
                        $this->PatchVisibility($el['popup']['items'], $vis);
                    } elseif ($child === 'items') {
                        $this->PatchVisibility($el['items'], $vis);
                    }
                }
            }
        }
        unset($el);
    }

    /** Formularteil für den gewählten Anbieter: Sichtbarkeit, Auswahl der Konten, Statuszeile, Anmeldefenster. */
    private function ApplyProviderToForm(array &$form): void
    {
        $provider = $this->ActiveProvider();
        $vis = $this->ProviderFormVisibility($provider);
        $this->PatchVisibility($form['elements'], $vis);
        if (isset($form['actions']) && is_array($form['actions'])) {
            $this->PatchVisibility($form['actions'], $vis);
        }
        $labels = $this->ProviderLoginLabels($provider);
        $patch = [
            'ProviderStatus'      => ['caption' => $this->ProviderStatusText()],
            'ProviderAccount'     => ['options' => $this->ProviderAccountOptions()],
            'ProviderLoginHint'   => ['caption' => $labels['hint']],
            'ProvUser'            => ['caption' => $labels['user']],
            'ProvSecret'          => ['caption' => $labels['secret']],
        ];
        $apply = function (array &$elements) use (&$apply, $patch): void {
            foreach ($elements as &$el) {
                if (!is_array($el)) {
                    continue;
                }
                if (isset($el['name'], $patch[$el['name']])) {
                    $el = array_merge($el, $patch[$el['name']]);
                }
                if (isset($el['items']) && is_array($el['items'])) {
                    $apply($el['items']);
                }
                if (isset($el['popup']['items']) && is_array($el['popup']['items'])) {
                    $apply($el['popup']['items']);
                }
            }
            unset($el);
        };
        $apply($form['elements']);
    }

    /** Zieht Statuszeile und Kontoauswahl im offenen Formular nach. */
    private function PushProviderFormState(): void
    {
        $this->UpdateFormField('ProviderStatus', 'caption', $this->ProviderStatusText());
        $this->UpdateFormField('ProviderAccount', 'options', json_encode($this->ProviderAccountOptions()));
    }

    /**
     * Auswahl des Anbieters im offenen Formular: blendet die zugehörigen Felder ein bzw. aus. Gespeichert wird
     * die Wahl erst mit "Übernehmen"; angemeldet wird danach.
     */
    public function ProviderChanged(string $Provider): void
    {
        if (!in_array($Provider, self::PROVIDERS, true)) {
            return;
        }
        // Sichtbarkeit nach der GEWÄHLTEN (noch nicht gespeicherten) Auswahl: Elementliste wie beim Öffnen bauen
        $tibber = ($Provider === 'tibber');
        $layout = $this->FormLayout(self::FORM_PANELS);
        foreach (self::TIBBER_ONLY_ELEMENTS as $name) {
            $visible = $tibber && !(isset($layout[$name]) && $layout[$name]['open'] === 'hidden');
            if ($name === 'PriceHomeID') {
                [, $hide] = $this->PriceHomeFieldState();
                $visible = $visible && !$hide;
            }
            $this->UpdateFormField($name, 'visible', $visible);
        }
        $this->UpdateFormField('PanelProvider', 'visible', !$tibber);
        $this->UpdateFormField('PriceResolution', 'visible', $Provider !== 'octopus');
        $this->UpdateFormField('PriceResolutionHint', 'visible', $Provider !== 'octopus');
        $labels = $this->ProviderLoginLabels($Provider);
        $this->UpdateFormField('ProviderLoginHint', 'caption', $labels['hint']);
        $this->UpdateFormField('ProvUser', 'caption', $labels['user']);
        $this->UpdateFormField('ProvSecret', 'caption', $labels['secret']);
    }

    /**
     * Anmeldefenster: meldet beim gewählten (gespeicherten) Anbieter an. Die Zugangsdaten werden nur bei Erfolg
     * als Attribut gespeichert, nie als Eigenschaft und nie im Protokoll.
     */
    public function ProviderLogin(string $User, string $Secret): string
    {
        if ($this->ActiveProvider() === 'tibber') {
            return $this->Translate('⚠️ First choose another provider than Tibber and click “Apply”, then sign in.');
        }
        $user = trim($User);
        $secret = trim($Secret);
        if ($user === '' || $secret === '') {
            return $this->Translate('⚠️ Please fill in both fields.');
        }
        $r = $this->ProviderSignIn($user, $secret, true);
        if (!$r['ok']) {
            return '❌ ' . sprintf($this->Translate('Login failed: %s'), $r['error']);
        }
        $this->WriteAttributeString('ProviderUser', $user);
        $this->WriteAttributeString('ProviderSecret', $secret);
        $this->WriteAttributeString('ProviderError', '');
        $this->WriteAttributeString('ProviderAccounts', '[]'); // neu laden - der Zugang kann ein anderer sein
        $this->WriteAttributeString('PriceCache', '{}');
        $this->WriteAttributeString('ProviderInfo', '{}');
        $this->WriteAttributeString('ProviderDispatches', '[]');
        $this->ProviderApplyState();
        $this->PushProviderFormState();
        return $this->ProviderStatusText();
    }

    /** Schaltfläche "Abmelden": löscht die gespeicherten Zugangsdaten und die zwischengespeicherten Daten. */
    public function ProviderLogout(): string
    {
        foreach (['ProviderUser', 'ProviderSecret', 'ProviderError', 'PriceCache'] as $a) {
            $this->WriteAttributeString($a, $a === 'PriceCache' ? '{}' : '');
        }
        $this->WriteAttributeString('ProviderSession', '{}');
        $this->WriteAttributeString('ProviderAccounts', '[]');
        $this->WriteAttributeString('ProviderInfo', '{}');
        $this->WriteAttributeString('ProviderDispatches', '[]');
        $this->WriteAttributeBoolean('ProviderLoginBlocked', false);
        if ($this->ActiveProvider() !== 'tibber') {
            $this->ProviderApplyState();
        }
        $this->PushProviderFormState();
        return $this->Translate('✅ Signed out - the stored access data was deleted.');
    }

    /** Schaltfläche "Konten und Preise neu laden". */
    public function ProviderReload(): string
    {
        if ($this->ActiveProvider() === 'tibber') {
            return $this->Translate('⚠️ First choose another provider than Tibber and click “Apply”.');
        }
        if ($this->ReadAttributeStringSafe('ProviderUser') === '') {
            return $this->Translate('⚠️ Not signed in.');
        }
        $this->WriteAttributeString('ProviderAccounts', '[]');
        $this->WriteAttributeBoolean('ProviderLoginBlocked', false);
        $this->ProviderApplyState();
        $this->PushProviderFormState();
        return $this->ProviderStatusText();
    }
}
