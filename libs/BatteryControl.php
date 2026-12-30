<?php

declare(strict_types=1);

/**
 * Smart-Modus eines Speichers bei Tibber ein- und ausschalten (seit 2.17.0).
 *
 * Nicht Teil von Tibbers offizieller API: Die Mutation `SetSmartControl` stammt aus einem
 * Netzwerk-Mitschnitt der Tibber-App (30.12.2026, ein- und ausgeschaltet, Antworten
 * `SMART_SELF_CONSUMPTION` bzw. `BASIC`) und kann sich jederzeit ändern.
 *
 * ACHTUNG Steuerhoheit: Ist der Smart-Modus an, steuert Tibber den Speicher selbst. Wer ihn
 * einschaltet, muss die eigene Speichersteuerung so lange ruhen lassen.
 *
 * Braucht die Methoden aus TibberBatteryProbe (KnownBatteries).
 */
trait TibberBatteryControl
{
    /**
     * Vertrag: ['contractVersion'=>'1.0', 'success'=>bool, 'error'=>string|null,
     *           'currentOperationMode'=>string|null (Rohwert, z. B. 'SMART_SELF_CONSUMPTION' | 'BASIC')]
     * $BatteryId = deviceId aus TIBBERGR_GetFlexDevices (type 'battery').
     */
    public function SetBatterySmartControl(string $BatteryId, bool $Enabled): array
    {
        $result = static function (bool $success, ?string $error, ?string $mode = null): array {
            return ['contractVersion' => '1.0', 'success' => $success, 'error' => $error, 'currentOperationMode' => $mode];
        };

        if ($this->ActiveProvider() !== 'tibber') {
            return $result(false, $this->Translate('ℹ️ Battery data is only available with Tibber.'));
        }
        if ($this->ReadPropertyStringSafe('Email') === '' || $this->GetPasswordSecret() === '') {
            return $result(false, $this->Translate('⚠️ No credentials (email/password) entered.'));
        }
        $homeId = $this->ReadPropertyStringSafe('Home_ID');
        if ($homeId === '' || $homeId === '0') {
            return $result(false, $this->Translate('No Grid Rewards home selected (Home_ID).'));
        }
        // Nur Speicher, die Tibber selbst für dieses Zuhause meldet - kein Schreiben auf Zuruf
        if (!in_array($BatteryId, array_column($this->KnownBatteries(), 'batteryId'), true)) {
            return $result(false, $this->Translate('Unknown battery. Use the deviceId from TIBBERGR_GetFlexDevices.'));
        }
        if (!$this->EnsureToken()) {
            return $result(false, $this->Translate('❌ Login failed - check email/password.'));
        }

        $query = 'mutation SetSmartControl($homeId: String!, $batteryId: String!, $enabled: Boolean!) {'
            . ' me { home(id: $homeId) { battery(id: $batteryId) {'
            . ' setSmartControl(enabled: $enabled) { currentOperationMode } } } } }';
        $r = $this->ProviderHttp('POST', self::GQL_URL, [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $this->ReadAttributeStringSafe('JWT'),
        ], (string) json_encode([
            'operationName' => 'SetSmartControl',
            'query'         => $query,
            'variables'     => ['homeId' => $homeId, 'batteryId' => $BatteryId, 'enabled' => $Enabled],
        ]));
        if ($r['status'] === 0) {
            return $result(false, $r['error']);
        }

        $json = json_decode($r['body'], true);
        $messages = [];
        foreach ((array) ($json['errors'] ?? []) as $e) {
            $messages[] = substr((string) ($e['message'] ?? '?'), 0, 200);
        }
        if ($messages) {
            return $result(false, implode(' | ', $messages));
        }
        $mode = $json['data']['me']['home']['battery']['setSmartControl']['currentOperationMode'] ?? null;
        if ($r['status'] >= 400 || !is_string($mode)) {
            return $result(false, 'HTTP ' . $r['status']);
        }
        $this->SendDebug('SetBatterySmartControl', ($Enabled ? 'on' : 'off') . ' -> ' . $mode, 0);
        return $result(true, null, $mode);
    }
}
