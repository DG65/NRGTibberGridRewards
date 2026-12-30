<?php

declare(strict_types=1);

/**
 * Einrichtungsassistent (seit 2.16.0) und die Anmeldefenster für Tibber.
 *
 * Grundsätze (SUITE.md "Einrichtungsassistent" und 9l):
 * - Zugangsdaten nie in Eigenschaften, kein IPS_SetProperty/IPS_ApplyChanges auf die eigene Instanz.
 * - Der Assistent prüft die Anmeldung schon beim "Weiter", übernimmt aber erst nach "OK" (Entwurf im Attribut).
 *   Bei "Abbrechen" bleibt alles wie vorher.
 * - Einstellungen (Anbieter, Zuhause, Konto) füllt er nur ins offene Formular ein; gespeichert werden sie mit
 *   "Übernehmen", dann übernimmt AssistantAdopt() auch die Zugangsdaten aus dem Entwurf.
 * - Mehrseitige Popups gibt es ab Symcon 9.1; darunter bleibt nur das Formular mit den Anmeldefenstern.
 *
 * Die Methoden Assistant* sind nur fürs Formular gedacht und KEIN Vertrag.
 */
trait TibberSetupAssistant
{
    private function AssistantAvailable(): bool
    {
        return function_exists('IPS_GetKernelVersion') && version_compare((string) @IPS_GetKernelVersion(), '9.1', '>=');
    }

    private function AssistantDraft(): array
    {
        $d = json_decode($this->ReadAttributeStringSafe('AssistantDraft'), true);
        return is_array($d) ? $d : [];
    }

    private function AssistantSaveDraft(array $draft): void
    {
        $this->WriteAttributeString('AssistantDraft', json_encode($draft));
    }

    private function AssistantClearDraft(): void
    {
        $this->WriteAttributeString('AssistantDraft', '{}');
    }

    /** Ist die Instanz noch gar nicht eingerichtet (dann öffnet sich der Assistent von selbst)? */
    private function AssistantSetupNeeded(): bool
    {
        if ($this->ReadPropertyBooleanSafe('DemoOverrideEnabled') || $this->ReadAttributeBooleanSafe('AssistantDone')) {
            return false;
        }
        if ($this->ActiveProvider() !== 'tibber') {
            return $this->ReadAttributeStringSafe('ProviderUser') === '';
        }
        return $this->GetPriceApiToken() === '' && $this->GetPasswordSecret() === '' && $this->ReadPropertyStringSafe('Email') === '';
    }

    // ---------------------------------------------------------------------
    // Zugangsprüfungen (ohne etwas zu speichern)
    // ---------------------------------------------------------------------

    /**
     * Anmeldung mit den Zugangsdaten der Tibber-App samt Zuhause-Liste.
     *
     * @return array{token:string,exp:int,homes:array}|null
     */
    private function CheckAppAccess(string $email, string $password): ?array
    {
        $result = $this->HttpPost(self::AUTH_URL, json_encode(['email' => $email, 'password' => $password]), false);
        $token = is_array($result) ? (string) ($result['token'] ?? '') : '';
        if ($token === '') {
            return null;
        }
        $homes = $this->HttpPost(self::GQL_URL, json_encode(['query' => '{ me { homes { id title } } }']), true, $token);
        return ['token' => $token, 'exp' => $this->DecodeJwtExp($token), 'homes' => is_array($homes) ? $homes : []];
    }

    /** Zuhause eines Preis-Zugangs als [['id', 'caption'], …] aus der Antwort der offiziellen API. */
    private function PriceHomeList(array $answer): array
    {
        $list = [];
        foreach (($answer['data']['viewer']['homes'] ?? []) as $home) {
            $list[] = ['id' => (string) $home['id'], 'caption' => (string) ($home['appNickname'] ?? ($home['address']['address1'] ?? $home['id']))];
        }
        return $list;
    }

    /** Zuhause des App-Zugangs als [['id', 'caption'], …]. */
    private function GridHomeList(array $answer): array
    {
        $list = [];
        foreach (($answer['data']['me']['homes'] ?? []) as $home) {
            $list[] = ['id' => (string) $home['id'], 'caption' => (string) ($home['title'] ?? $home['id'])];
        }
        return $list;
    }

    // ---------------------------------------------------------------------
    // Entwurf: was steht für den nächsten Schritt zur Verfügung?
    // ---------------------------------------------------------------------

    private function AssistantProvider(array $draft): string
    {
        $p = (string) ($draft['provider'] ?? '');
        return in_array($p, self::PROVIDERS, true) ? $p : $this->ActiveProvider();
    }

    private function AssistantPriceHomes(array $draft): array
    {
        if (isset($draft['price']['homes'])) {
            return $this->PriceHomeList($draft['price']['homes']);
        }
        if ($this->GetPriceApiToken() === '') {
            return [];
        }
        $stored = json_decode($this->ReadAttributeStringSafe('PriceHomes'), true);
        return is_array($stored) ? $this->PriceHomeList($stored) : [];
    }

    /** Gibt es einen Zugang zur Tibber-App (neu im Entwurf oder schon gespeichert)? */
    private function AssistantHasApp(array $draft): bool
    {
        return isset($draft['app']) || ($this->GetPasswordSecret() !== '' && $this->ReadPropertyStringSafe('Email') !== '');
    }

    private function AssistantGridHomes(array $draft): array
    {
        if (isset($draft['app']['homes'])) {
            return $this->GridHomeList($draft['app']['homes']);
        }
        if (!$this->AssistantHasApp($draft)) {
            return [];
        }
        $stored = json_decode($this->ReadAttributeStringSafe('Homes'), true);
        return is_array($stored) ? $this->GridHomeList($stored) : [];
    }

    private function AssistantAccounts(array $draft): array
    {
        $provider = $this->AssistantProvider($draft);
        if (($draft['login']['provider'] ?? '') === $provider) {
            return (array) $draft['login']['accounts'];
        }
        if ($provider !== $this->ActiveProvider()) {
            return [];
        }
        $stored = json_decode($this->ReadAttributeStringSafe('ProviderAccounts'), true);
        return is_array($stored) ? $stored : [];
    }

    /** Gewählter oder naheliegender Eintrag einer Liste: Wahl im Entwurf, sonst gespeicherte Wahl, sonst der erste. */
    private function AssistantPick(array $list, string $chosen, string $stored): string
    {
        $ids = array_map(static function ($e) {
            return (string) $e['id'];
        }, $list);
        foreach ([$chosen, $stored] as $candidate) {
            if ($candidate !== '' && in_array($candidate, $ids, true)) {
                return $candidate;
            }
        }
        return $ids[0] ?? '';
    }

    // ---------------------------------------------------------------------
    // Seiten
    // ---------------------------------------------------------------------

    /** Das Popup mit allen Seiten; öffnet sich von selbst, solange die Instanz nicht eingerichtet ist. */
    private function AssistantForm(): array
    {
        $open = $this->AssistantSetupNeeded();
        // Beim automatischen Öffnen einen alten Entwurf verwerfen - aber keinen bestätigten, der noch auf
        // "Übernehmen" wartet (z. B. nach dem Anmeldefenster, falls das Formular neu geladen wird).
        if ($open && empty($this->AssistantDraft()['confirmed'])) {
            $this->AssistantClearDraft();
        }
        $hasToken = $this->GetPriceApiToken() !== '';
        $hasApp = $this->GetPasswordSecret() !== '';
        $signedIn = $this->ReadAttributeStringSafe('ProviderUser') !== '' ? $this->ActiveProvider() : '';

        $loginPage = function (string $provider, string $prefix) use ($signedIn): array {
            $labels = $this->ProviderLoginLabels($provider);
            $items = [['type' => 'Label', 'caption' => $labels['hint']]];
            if ($signedIn === $provider) {
                $items[] = ['type' => 'Label', 'caption' => $this->Translate('✅ You are already signed in. Leave both fields empty to keep the access.')];
            }
            $items[] = ['type' => 'ValidationTextBox', 'name' => $prefix . 'User', 'caption' => $labels['user']];
            $items[] = ['type' => 'PasswordTextBox', 'name' => $prefix . 'Secret', 'caption' => $labels['secret']];
            $items[] = ['type' => 'Label', 'caption' => $this->Translate('With “Next” the module signs in. The access data is stored only inside this instance.')];
            return [
                'name' => $provider, 'caption' => $this->Translate('Sign in'),
                'items' => $items,
                'validate' => 'return TIBBERGR_AssistantCheckProvider($id, "' . $provider . '", $' . $prefix . 'User, $' . $prefix . 'Secret);',
                'nextPage' => 'return "konto";',
            ];
        };

        $pages = [
            [
                'name' => 'anbieter', 'caption' => $this->Translate('Electricity provider'),
                'items' => [
                    ['type' => 'Label', 'caption' => $this->Translate('This assistant sets up the module step by step. Nothing is saved until you finish it, and settings only take effect with “Apply”.')],
                    ['type' => 'Select', 'name' => 'WizProvider', 'caption' => $this->Translate('Electricity provider'), 'value' => $this->ActiveProvider(), 'options' => [
                        ['caption' => $this->Translate('Tibber (with Grid Rewards)'), 'value' => 'tibber'],
                        ['caption' => $this->Translate('Octopus Energy Germany (beta)'), 'value' => 'octopus'],
                        ['caption' => $this->Translate('Ostrom (beta)'), 'value' => 'ostrom'],
                    ]],
                ],
                'onConfirm' => 'TIBBERGR_AssistantSetProvider($id, $WizProvider);',
                'nextPage' => 'return $WizProvider === "tibber" ? "preise" : $WizProvider;',
            ],
            [
                'name' => 'preise', 'caption' => $this->Translate('Price curve'),
                'items' => array_merge(
                    [['type' => 'Label', 'caption' => $this->Translate('For the price curve Tibber needs an access token (called “Personal Access Token” there) from developer.tibber.com/settings/access-token. It is not the app password. Leave the field empty if you only want Grid Rewards.')]],
                    $hasToken ? [['type' => 'Label', 'caption' => $this->Translate('✅ An access token is already stored. Leave the field empty to keep it.')]] : [],
                    [['type' => 'PasswordTextBox', 'name' => 'WizToken', 'caption' => $this->Translate('Access token')]]
                ),
                'validate' => 'return TIBBERGR_AssistantCheckToken($id, $WizToken);',
                'nextPage' => 'return "rewards";',
            ],
            [
                'name' => 'rewards', 'caption' => $this->Translate('Grid Rewards'),
                'items' => array_merge(
                    [['type' => 'Label', 'caption' => $this->Translate('Optional: with the access data of your Tibber app the module receives the Grid Reward signal. Leave the password empty to skip this step.')]],
                    $hasApp ? [['type' => 'Label', 'caption' => $this->Translate('✅ Access data of the Tibber app is already stored. Leave the password empty to keep it.')]] : [],
                    [
                        ['type' => 'ValidationTextBox', 'name' => 'WizEmail', 'caption' => $this->Translate('Tibber app – email'), 'value' => $this->ReadPropertyStringSafe('Email')],
                        ['type' => 'PasswordTextBox', 'name' => 'WizPassword', 'caption' => $this->Translate('Tibber app – password')],
                    ]
                ),
                'validate' => 'return TIBBERGR_AssistantCheckApp($id, $WizEmail, $WizPassword);',
                'nextPage' => 'return "zuhause";',
            ],
            [
                'name' => 'zuhause', 'caption' => $this->Translate('Home'),
                'items' => 'return TIBBERGR_AssistantPage($id, "zuhause");',
                'onConfirm' => 'TIBBERGR_AssistantSetHomes($id, isset($WizPriceHome) ? (string) $WizPriceHome : "", isset($WizGridHome) ? (string) $WizGridHome : "");',
                'nextPage' => 'return "fertig";',
            ],
            $loginPage('octopus', 'WizO'),
            $loginPage('ostrom', 'WizS'),
            [
                'name' => 'konto', 'caption' => $this->Translate('Account / contract'),
                'items' => 'return TIBBERGR_AssistantPage($id, "konto");',
                'onConfirm' => 'TIBBERGR_AssistantSetAccount($id, isset($WizAccount) ? (string) $WizAccount : "");',
                'nextPage' => 'return "fertig";',
            ],
            [
                'name' => 'fertig', 'caption' => $this->Translate('Check'),
                'items' => 'return TIBBERGR_AssistantPage($id, "fertig");',
                'onConfirm' => 'echo TIBBERGR_AssistantApply($id);',
                'nextPage' => -1,
            ],
        ];

        return [
            'type' => 'PopupAlert', 'name' => 'AssistantPopup', 'visible' => $open,
            'popup' => ['caption' => $this->Translate('Setup assistant'), 'width' => '800px', 'closeCaption' => $this->Translate('Cancel'), 'initialPage' => 'anbieter', 'pages' => $pages],
        ];
    }

    /** Schaltfläche "Einrichtungsassistent": immer ab der ersten Seite, alter Entwurf verworfen. */
    public function AssistantOpen(): void
    {
        $this->AssistantClearDraft();
        $this->UpdateFormField('AssistantPopup', 'popup.initialPage', 'anbieter');
        $this->UpdateFormField('AssistantPopup', 'visible', true);
    }

    public function AssistantSetProvider(string $Provider): void
    {
        if (!in_array($Provider, self::PROVIDERS, true)) {
            return;
        }
        $d = $this->AssistantDraft();
        $d['provider'] = $Provider;
        $d['confirmed'] = false;
        $this->AssistantSaveDraft($d);
    }

    /** Prüft den Zugangsschlüssel; '' = weiter, sonst die Meldung (Symcon bleibt dann auf der Seite). */
    public function AssistantCheckToken(string $Token): string
    {
        $token = trim($Token);
        if ($token === '') {
            return ''; // freiwillig: ein gespeicherter oder schon geprüfter Schlüssel bleibt
        }
        [$answer, $error] = $this->QueryPriceHomes($token);
        if ($error !== '') {
            return $error;
        }
        $d = $this->AssistantDraft();
        $d['price'] = ['token' => $token, 'homes' => $answer];
        $this->AssistantSaveDraft($d);
        return '';
    }

    /** Prüft die Zugangsdaten der Tibber-App; '' = weiter, sonst die Meldung. */
    public function AssistantCheckApp(string $Email, string $Password): string
    {
        $email = trim($Email);
        $d = $this->AssistantDraft();
        if ($Password === '') {
            // übersprungen, oder die gespeicherten bzw. schon geprüften Zugangsdaten bleiben
            $keepStored = $email === '' || ($email === $this->ReadPropertyStringSafe('Email') && $this->GetPasswordSecret() !== '');
            if ($keepStored || isset($d['app'])) {
                return '';
            }
            return $this->Translate('⚠️ Please enter the password as well, or clear the email address to skip this step.');
        }
        if ($email === '') {
            return $this->Translate('⚠️ Please fill in both fields.');
        }
        $access = $this->CheckAppAccess($email, $Password);
        if ($access === null) {
            return $this->Translate('❌ Login failed - check email/password.');
        }
        $d['app'] = ['email' => $email, 'password' => $Password, 'jwt' => $access['token'], 'exp' => $access['exp'], 'homes' => $access['homes']];
        $this->AssistantSaveDraft($d);
        return '';
    }

    /** Meldet bei Octopus bzw. Ostrom an und lädt die Konten; '' = weiter, sonst die Meldung. */
    public function AssistantCheckProvider(string $Provider, string $User, string $Secret): string
    {
        if ($Provider !== 'octopus' && $Provider !== 'ostrom') {
            return '';
        }
        $user = trim($User);
        $secret = trim($Secret);
        $d = $this->AssistantDraft();
        if ($user === '' && $secret === '') {
            $stored = $this->ActiveProvider() === $Provider && $this->ReadAttributeStringSafe('ProviderUser') !== '';
            if ($stored || ($d['login']['provider'] ?? '') === $Provider) {
                return '';
            }
            return $this->Translate('⚠️ Please fill in both fields.');
        }
        if ($user === '' || $secret === '') {
            return $this->Translate('⚠️ Please fill in both fields.');
        }
        $client = $Provider === 'octopus' ? $this->OctopusClient() : $this->OstromClient();
        $login = $client->Login($user, $secret, time());
        if (!$login['ok']) {
            return '❌ ' . sprintf($this->Translate('Login failed: %s'), $login['error']);
        }
        $r = $Provider === 'octopus' ? $client->Accounts($login['token']) : $client->Contracts($login['token']);
        if (!$r['ok']) {
            return '⚠️ ' . sprintf($this->Translate('Loading the accounts failed: %s'), $r['error']);
        }
        $accounts = $this->ProviderAccountList($Provider, $r);
        if (count($accounts) === 0) {
            return $this->Translate('The access works, but no account or contract was found.');
        }
        $d['login'] = ['provider' => $Provider, 'user' => $user, 'secret' => $secret, 'token' => $login['token'], 'exp' => $login['exp'], 'accounts' => $accounts];
        $this->AssistantSaveDraft($d);
        return '';
    }

    public function AssistantSetHomes(string $PriceHome, string $GridHome): void
    {
        $d = $this->AssistantDraft();
        $d['priceHome'] = $PriceHome;
        $d['gridHome'] = $GridHome;
        $this->AssistantSaveDraft($d);
    }

    public function AssistantSetAccount(string $Account): void
    {
        $d = $this->AssistantDraft();
        $d['account'] = $Account;
        $this->AssistantSaveDraft($d);
    }

    /** Inhalt der Seiten, die vom bisherigen Verlauf abhängen. */
    public function AssistantPage(string $Page): array
    {
        $d = $this->AssistantDraft();
        if ($Page === 'zuhause') {
            return $this->AssistantHomeItems($d);
        }
        if ($Page === 'konto') {
            return $this->AssistantAccountItems($d);
        }
        return $this->AssistantSummaryItems($d);
    }

    private function AssistantLabel(string $text): array
    {
        return ['type' => 'Label', 'caption' => $text];
    }

    private function AssistantSelect(string $name, string $caption, array $list, string $value): array
    {
        $options = [];
        foreach ($list as $e) {
            $options[] = ['caption' => (string) ($e['caption'] ?? ($e['label'] ?? $e['id'])), 'value' => (string) $e['id']];
        }
        return ['type' => 'Select', 'name' => $name, 'caption' => $caption, 'options' => $options, 'value' => $value];
    }

    private function AssistantHomeItems(array $d): array
    {
        $items = [];
        $price = $this->AssistantPriceHomes($d);
        if (count($price) > 1) {
            $items[] = $this->AssistantSelect('WizPriceHome', $this->Translate('Home for the price curve'), $price,
                $this->AssistantPick($price, (string) ($d['priceHome'] ?? ''), $this->ReadPropertyStringSafe('PriceHomeID')));
        } elseif (count($price) === 1) {
            $items[] = $this->AssistantLabel(sprintf($this->Translate('🔗 Home for the price curve: %s (automatic: the only home of this access)'), $price[0]['caption']));
        } else {
            $items[] = $this->AssistantLabel($this->Translate('ℹ️ No access token: there will be no price curve.'));
        }

        $grid = $this->AssistantGridHomes($d);
        if (!$this->AssistantHasApp($d)) {
            $items[] = $this->AssistantLabel($this->Translate('ℹ️ Grid Rewards are not set up.'));
        } elseif (count($grid) > 1) {
            $items[] = $this->AssistantSelect('WizGridHome', $this->Translate('Home for Grid Rewards'), $grid,
                $this->AssistantPick($grid, (string) ($d['gridHome'] ?? ''), $this->ReadPropertyStringSafe('Home_ID')));
        } elseif (count($grid) === 1) {
            $items[] = $this->AssistantLabel(sprintf($this->Translate('🔗 Home for Grid Rewards: %s (the only one)'), $grid[0]['caption']));
        } else {
            $items[] = $this->AssistantLabel($this->Translate('⚠️ No home found for the Tibber app account.'));
        }
        return $items;
    }

    private function AssistantAccountItems(array $d): array
    {
        $accounts = $this->AssistantAccounts($d);
        if (count($accounts) > 1) {
            return [$this->AssistantSelect('WizAccount', $this->Translate('Account / contract'), $accounts,
                $this->AssistantPick($accounts, (string) ($d['account'] ?? ''), $this->ReadPropertyStringSafe('ProviderAccount')))];
        }
        if (count($accounts) === 1) {
            return [$this->AssistantLabel(sprintf($this->Translate('🔗 Account / contract: %s (the only one)'), (string) ($accounts[0]['label'] ?? $accounts[0]['id'])))];
        }
        return [$this->AssistantLabel($this->Translate('⚠️ No account or contract was found. Go back and sign in again.'))];
    }

    private function AssistantSummaryItems(array $d): array
    {
        $provider = $this->AssistantProvider($d);
        $names = ['tibber' => 'Tibber', 'octopus' => 'Octopus Energy', 'ostrom' => 'Ostrom'];
        $items = [$this->AssistantLabel(sprintf($this->Translate('Electricity provider: %s'), $names[$provider]))];

        $count = $this->AssistantPriceCheck($d);
        if ($count === null) {
            $items[] = $this->AssistantLabel($this->Translate('ℹ️ No price curve (no access token or no home).'));
        } elseif ($count > 0) {
            $items[] = $this->AssistantLabel(sprintf($this->Translate('✅ Price curve: %d price periods loaded.'), $count));
        } else {
            $items[] = $this->AssistantLabel($this->Translate('⚠️ The price curve could not be loaded. You can finish anyway; the module tries again.'));
        }

        if ($provider === 'tibber') {
            if (isset($d['app'])) {
                $items[] = $this->AssistantLabel($this->Translate('✅ Grid Rewards: sign-in to the Tibber app was successful.'));
            } elseif ($this->AssistantHasApp($d)) {
                $items[] = $this->AssistantLabel($this->Translate('✅ Grid Rewards: the stored access is kept.'));
            } else {
                $items[] = $this->AssistantLabel($this->Translate('ℹ️ Grid Rewards are not set up.'));
            }
        }
        $items[] = $this->AssistantLabel($this->Translate('“OK” fills in the form. Then click “Apply” if it is offered – only then are the settings taken over.'));
        return $items;
    }

    /** Ruft die Preise probeweise ab: Zahl der Zeitabschnitte, 0 bei Fehler, null wenn kein Zugang da ist. */
    private function AssistantPriceCheck(array $d): ?int
    {
        $provider = $this->AssistantProvider($d);
        if ($provider === 'tibber') {
            $token = (string) ($d['price']['token'] ?? $this->GetPriceApiToken());
            $homes = $this->AssistantPriceHomes($d);
            $home = $this->AssistantPick($homes, (string) ($d['priceHome'] ?? ''), $this->ReadPropertyStringSafe('PriceHomeID'));
            if ($token === '' || $home === '') {
                return null;
            }
            $info = $this->QueryPriceInfo($token, $home, '');
            return $info === null ? 0 : count((array) ($info['today'] ?? [])) + count((array) ($info['tomorrow'] ?? []));
        }

        $accounts = $this->AssistantAccounts($d);
        $account = $this->AssistantPick($accounts, (string) ($d['account'] ?? ''), $this->ReadPropertyStringSafe('ProviderAccount'));
        if ($account === '') {
            return null;
        }
        if (($d['login']['provider'] ?? '') === $provider) {
            $token = (string) $d['login']['token'];
        } else {
            $token = $provider === $this->ActiveProvider() ? $this->ProviderToken() : '';
        }
        if ($token === '') {
            return null;
        }
        if ($provider === 'octopus') {
            $r = $this->OctopusClient()->PriceSlots($token, $account, time());
        } else {
            $zip = '';
            foreach ($accounts as $a) {
                if ((string) $a['id'] === $account) {
                    $zip = (string) ($a['zip'] ?? '');
                }
            }
            $r = $this->OstromClient()->PriceSlots($token, $zip, 'QUARTER_HOUR', time());
            if (!$r['ok']) {
                $r = $this->OstromClient()->PriceSlots($token, $zip, 'HOUR', time());
            }
        }
        return $r['ok'] ? count($r['slots']) : 0;
    }

    // ---------------------------------------------------------------------
    // Abschluss und Übernahme
    // ---------------------------------------------------------------------

    /** Die Einstellungen, die sich aus dem Entwurf ergeben (Eigenschaft => Wert). */
    private function AssistantTargets(array $d): array
    {
        $provider = $this->AssistantProvider($d);
        $targets = ['Provider' => $provider];
        if ($provider !== 'tibber') {
            $accounts = $this->AssistantAccounts($d);
            $targets['ProviderAccount'] = count($accounts) > 1
                ? $this->AssistantPick($accounts, (string) ($d['account'] ?? ''), $this->ReadPropertyStringSafe('ProviderAccount'))
                : '0';
            return $targets;
        }

        $price = $this->AssistantPriceHomes($d);
        if (count($price) > 1) {
            $targets['PriceHomeID'] = $this->AssistantPick($price, (string) ($d['priceHome'] ?? ''), $this->ReadPropertyStringSafe('PriceHomeID'));
        } elseif (isset($d['price'])) {
            $targets['PriceHomeID'] = '0'; // einziges Zuhause gilt automatisch
        }

        $grid = $this->AssistantGridHomes($d);
        if (isset($d['app'])) {
            $targets['Email'] = (string) $d['app']['email'];
            $targets['Active'] = true;
        }
        if (count($grid) > 0 && (isset($d['app']) || ($d['gridHome'] ?? '') !== '')) {
            $targets['Home_ID'] = $this->AssistantPick($grid, (string) ($d['gridHome'] ?? ''), $this->ReadPropertyStringSafe('Home_ID'));
        }
        return $targets;
    }

    /** "OK" auf der letzten Seite. */
    public function AssistantApply(): string
    {
        $d = $this->AssistantDraft();
        if (!isset($d['provider'])) {
            return $this->Translate('⚠️ Nothing to take over - please start the assistant again.');
        }
        // Nur Felder anfassen, die sich wirklich ändern: Schreiben in Auswahllisten aus einem Assistenten heraus
        // ist heikel (SUITE.md "Einrichtungsassistent", Regel 2), und unveränderte Werte braucht es nicht.
        $targets = [];
        foreach ($this->AssistantTargets($d) as $name => $value) {
            $current = is_bool($value) ? $this->ReadPropertyBooleanSafe($name) : $this->ReadPropertyStringSafe($name);
            if ($current !== $value) {
                $targets[$name] = $value;
            }
        }
        $d['confirmed'] = true;
        $this->AssistantSaveDraft($d);
        $this->WriteAttributeBoolean('AssistantDone', true);

        if ($targets === []) {
            // Nichts an den Einstellungen zu ändern (z. B. nur ein neuer Zugangsschlüssel): sofort übernehmen.
            $this->AssistantAdopt();
            $this->ApplyRuntime();
            return $this->Translate('✅ Access data saved. No setting had to be changed.');
        }

        // Erst die Auswahllisten, dann die Werte - sonst kennt das Feld den Wert noch nicht.
        $this->AssistantPushOptions($d, $targets);
        if (isset($targets['Provider'])) {
            $this->ProviderChanged($targets['Provider']);
        }
        if (isset($targets['PriceHomeID']) && count($this->AssistantPriceHomes($d)) > 1) {
            $this->UpdateFormField('PriceHomeID', 'visible', true);
        }
        foreach ($targets as $name => $value) {
            $this->UpdateFormField($name, 'value', $value);
        }
        return $this->Translate('✅ The form is filled in. Now click “Apply” - only then is everything taken over.')
            . "\n\n" . $this->Translate('If a field does not show its new value, set it by hand:')
            . "\n" . implode("\n", $this->AssistantTargetLines($d, $targets));
    }

    /** Die einzustellenden Werte in Klartext (Feldname wie im Formular: Wert). */
    private function AssistantTargetLines(array $d, array $targets): array
    {
        $names = ['tibber' => 'Tibber', 'octopus' => 'Octopus Energy', 'ostrom' => 'Ostrom'];
        $pick = static function (array $list, string $id): string {
            foreach ($list as $e) {
                if ((string) $e['id'] === $id) {
                    return (string) ($e['caption'] ?? ($e['label'] ?? $id));
                }
            }
            return '';
        };
        $lines = [];
        foreach ($targets as $name => $value) {
            switch ($name) {
                case 'Provider':
                    $label = 'Electricity provider';
                    $text = $names[$value];
                    break;
                case 'ProviderAccount':
                    $label = 'Account / contract';
                    $text = $pick($this->AssistantAccounts($d), (string) $value);
                    break;
                case 'PriceHomeID':
                    $label = 'Home for the price curve';
                    $text = $pick($this->AssistantPriceHomes($d), (string) $value);
                    break;
                case 'Home_ID':
                    $label = 'Home';
                    $text = $pick($this->AssistantGridHomes($d), (string) $value);
                    break;
                case 'Email':
                    $label = 'Tibber app – email';
                    $text = (string) $value;
                    break;
                default:
                    $label = 'Active';
                    $text = $this->Translate('on');
            }
            if ($text !== '') {
                $lines[] = '• ' . $this->Translate($label) . ': ' . $text;
            }
        }
        return $lines;
    }

    /** Neue Einträge für die Auswahllisten, deren Wert gleich gesetzt wird. */
    private function AssistantPushOptions(array $d, array $targets): void
    {
        $please = [['caption' => $this->Translate('Please select'), 'value' => '0']];
        $toOptions = static function (array $list): array {
            $options = [];
            foreach ($list as $e) {
                $options[] = ['caption' => (string) ($e['caption'] ?? ($e['label'] ?? $e['id'])), 'value' => (string) $e['id']];
            }
            return $options;
        };
        if (isset($targets['PriceHomeID'])) {
            $this->UpdateFormField('PriceHomeID', 'options', json_encode(array_merge($please, $toOptions($this->AssistantPriceHomes($d)))));
        }
        if (isset($targets['Home_ID'])) {
            $this->UpdateFormField('Home_ID', 'options', json_encode(array_merge($please, $toOptions($this->AssistantGridHomes($d)))));
        }
        if (isset($targets['ProviderAccount'])) {
            $this->UpdateFormField('ProviderAccount', 'options', json_encode(array_merge(
                [['caption' => $this->Translate('Automatic (the only account)'), 'value' => '0']],
                $toOptions($this->AssistantAccounts($d))
            )));
        }
    }

    /**
     * Übernimmt die Zugangsdaten aus dem bestätigten Entwurf, wenn die gespeicherten Einstellungen dazu passen.
     * Ein nicht bestätigter oder nicht passender Entwurf wird verworfen. Aufgerufen aus ApplyChanges().
     */
    private function AssistantAdopt(): void
    {
        $d = $this->AssistantDraft();
        if ($d === []) {
            return;
        }
        $this->AssistantClearDraft();
        $provider = (string) ($d['provider'] ?? '');
        if (empty($d['confirmed']) || $provider !== $this->ActiveProvider()) {
            return;
        }
        if ($provider === 'tibber') {
            if (isset($d['price'])) {
                $this->StorePriceAccess((string) $d['price']['token'], (array) $d['price']['homes']);
            }
            if (isset($d['app']) && (string) $d['app']['email'] === $this->ReadPropertyStringSafe('Email')) {
                $this->WriteAttributeString('PasswordSecret', (string) $d['app']['password']);
                $this->WriteAttributeString('JWT', (string) $d['app']['jwt']);
                $this->WriteAttributeInteger('JWT_Exp', (int) $d['app']['exp']);
                $this->WriteAttributeString('Homes', json_encode($d['app']['homes']));
            }
            return;
        }
        if (($d['login']['provider'] ?? '') !== $provider) {
            return;
        }
        $this->WriteAttributeString('ProviderUser', (string) $d['login']['user']);
        $this->WriteAttributeString('ProviderSecret', (string) $d['login']['secret']);
        $this->WriteAttributeString('ProviderSession', json_encode(['token' => $d['login']['token'], 'exp' => $d['login']['exp']]));
        $this->WriteAttributeString('ProviderAccounts', json_encode($d['login']['accounts']));
        $this->WriteAttributeString('ProviderError', '');
        $this->WriteAttributeBoolean('ProviderLoginBlocked', false);
        $this->WriteAttributeString('ProviderInfo', '{}');
        $this->WriteAttributeString('ProviderDispatches', '[]');
        $this->WriteAttributeString('PriceCache', '{}');
        $this->WriteAttributeString('ProviderCacheFor', $provider);
    }

    private function StorePriceAccess(string $token, array $answer): void
    {
        if ($token !== $this->GetPriceApiToken()) {
            $this->WriteAttributeString('PriceCache', '{}');
        }
        $this->WriteAttributeString('PriceApiTokenSecret', $token);
        $this->WriteAttributeString('PriceHomes', json_encode($answer));
        $this->WriteAttributeString('PriceHomesToken', md5($token));
        $this->WriteAttributeString('PriceHomesError', '');
    }

    // ---------------------------------------------------------------------
    // Anmeldefenster für Tibber (ersetzen die früheren Passwortfelder des Formulars)
    // ---------------------------------------------------------------------

    /** Anmeldefenster "Tibber-App": speichert die Zugangsdaten nur bei Erfolg. */
    public function AppLogin(string $Email, string $Password): string
    {
        if ($this->ActiveProvider() !== 'tibber') {
            return $this->Translate('⚠️ First choose Tibber as provider and click “Apply”.');
        }
        $email = trim($Email);
        if ($email === '' || $Password === '') {
            return $this->Translate('⚠️ Please fill in both fields.');
        }
        $access = $this->CheckAppAccess($email, $Password);
        if ($access === null) {
            return $this->Translate('❌ Login failed - check email/password.');
        }
        $this->AssistantSaveDraft([
            'provider' => 'tibber', 'confirmed' => true,
            'app' => ['email' => $email, 'password' => $Password, 'jwt' => $access['token'], 'exp' => $access['exp'], 'homes' => $access['homes']],
        ]);
        $options = [['caption' => $this->Translate('Please select'), 'value' => '0']];
        foreach ($this->GridHomeList($access['homes']) as $home) {
            $options[] = ['caption' => $home['caption'], 'value' => $home['id']];
        }
        $this->UpdateFormField('Home_ID', 'options', json_encode($options));

        if ($email !== $this->ReadPropertyStringSafe('Email')) {
            // Die E-Mail-Adresse ist eine Einstellung: erst mit "Übernehmen" wird alles zusammen gespeichert.
            $this->UpdateFormField('Email', 'value', $email);
            return $this->Translate('✅ Signed in. Now click “Apply” - only then is the access stored.');
        }
        $this->AssistantAdopt();
        $this->ApplyRuntime();
        $this->UpdateFormField('AppStatus', 'caption', $this->AppStatusText());
        return $this->Translate('✅ Signed in - the access data was stored.');
    }

    /** Anmeldefenster "Zugangsschlüssel": prüft den Schlüssel und speichert ihn nur bei Erfolg. */
    public function SetPriceToken(string $Token): string
    {
        if ($this->ActiveProvider() !== 'tibber') {
            return $this->Translate('⚠️ First choose Tibber as provider and click “Apply”.');
        }
        $token = trim($Token);
        if ($token === '') {
            return $this->Translate('⚠️ No access token (Personal Access Token) entered.');
        }
        [$answer, $error] = $this->QueryPriceHomes($token);
        if ($error !== '') {
            return '⚠️ ' . $error;
        }
        $this->StorePriceAccess($token, $answer);
        $this->ApplyRuntime();
        $this->UpdateFormField('PriceHomeID', 'options', json_encode($this->BuildPriceHomeOptions()));
        $this->PushPriceHomeFieldState();
        $this->UpdateFormField('TokenStatus', 'caption', $this->TokenStatusText());
        return sprintf($this->Translate('✅ %d home(s) found.'), count($this->PriceHomeList($answer)));
    }

    private function AppStatusText(): string
    {
        return $this->GetPasswordSecret() === ''
            ? $this->Translate('ℹ️ Tibber app: not signed in. Grid Rewards need this access.')
            : $this->Translate('✅ Tibber app: access data is stored.');
    }

    private function TokenStatusText(): string
    {
        return $this->GetPriceApiToken() === ''
            ? $this->Translate('ℹ️ No access token stored. The price curve needs it.')
            : $this->Translate('✅ Access token is stored.');
    }
}
