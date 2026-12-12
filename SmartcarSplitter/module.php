<?php

class SmartcarSplitter extends IPSModuleStrict
{
    private const VEHICLE_API_URL = 'https://vehicle.api.smartcar.com/v3';
    private const VEHICLE_MODULE_ID = '{1E1B7C9A-2D4F-4E8A-9C3B-7F6D5A4E2B10}';
    private const CONFIGURATOR_MODULE_ID = '{8C5C7F4E-2A6D-4B9C-9D2A-1E3F5A7B9C10}';
    private const CONNECT_CONTROL_MODULE_ID = '{9486D575-BE8C-4ED8-B5B5-20930E26DE6F}';

    public function Create(): void
    {
        parent::Create();

        $this->RegisterHook('smartcar_' . $this->InstanceID);

        $this->RegisterPropertyString('ClientID', '');
        $this->RegisterPropertyString('ClientSecret', '');
        $this->RegisterPropertyString('ManualRedirectURI', '');
        $this->RegisterPropertyString('ManagementToken', '');
        $this->RegisterPropertyString('ApplicationID', '');
        $this->RegisterPropertyInteger('CommandTimeout', 300);

        $this->RegisterAttributeString('ApplicationAccessToken', '');
        $this->RegisterAttributeInteger('TokenExpiresAt', 0);
        $this->RegisterAttributeString('RedirectURI', '');
        $this->RegisterAttributeString('PendingConnectStates', '{}');

        $this->RegisterTimer(
            'TokenTimer',
            0,
            'SMCARS_RequestApplicationAccessToken($_IPS["TARGET"]);'
        );
        $this->RegisterTimer(
            'ConnectionRefreshTimer',
            0,
            'SMCARS_RefreshConfiguratorAfterWebhook($_IPS["TARGET"]);'
        );
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $hookAddress = 'smartcar_' . $this->InstanceID;
        $hookPath = '/hook/' . $hookAddress;

        $manualRedirectURI = trim($this->ReadPropertyString('ManualRedirectURI'));
        $redirectURI = $manualRedirectURI !== ''
            ? $manualRedirectURI
            : $this->BuildSymconConnectURL($hookPath);

        $this->WriteAttributeString('RedirectURI', $redirectURI);

        $this->SendDebug(
            'ApplyChanges',
            'Hook/Redirect URI: ' . $redirectURI,
            0
        );

        $this->SetStatus(102);

        if (
            trim($this->ReadPropertyString('ClientID')) === ''
            || trim($this->ReadPropertyString('ClientSecret')) === ''
        ) {
            $this->SetStatus(201);
            $this->SetTimerInterval('TokenTimer', 0);
            return;
        }

        $this->RequestApplicationAccessToken();
    }

    public function GetConfigurationForm(): string
    {
        $redirectURI = $this->ReadAttributeString('RedirectURI');
        $hookAddress = 'smartcar_' . $this->InstanceID;
        $hookPath = '/hook/' . $hookAddress;

        $form = [
            'elements' => [
                [
                    'type' => 'Label',
                    'caption' => 'Lokaler Smartcar Hook-Pfad: ' . $hookPath
                ],
                [
                    'type' => 'Label',
                    'caption' => $redirectURI !== ''
                        ? 'Aktuelle Redirect-/Webhook-URL: ' . $redirectURI
                        : 'Aktuelle Redirect-/Webhook-URL: (leer – Symcon Connect nicht gefunden)'
                ],
                [
                    'type' => 'ValidationTextBox',
                    'name' => 'ManualRedirectURI',
                    'caption' => 'Redirect-/Webhook-URI manuell überschreiben'
                ],
                [
                    'type' => 'ValidationTextBox',
                    'name' => 'ClientID',
                    'caption' => 'Client ID'
                ],
                [
                    'type' => 'ValidationTextBox',
                    'name' => 'ClientSecret',
                    'caption' => 'Client Secret'
                ],
                [
                    'type' => 'ValidationTextBox',
                    'name' => 'ApplicationID',
                    'caption' => 'Application ID für Smartcar Connect'
                ],
                [
                    'type' => 'ValidationTextBox',
                    'name' => 'ManagementToken',
                    'caption' => 'Application Management Token'
                ],
                [
                    'type' => 'NumberSpinner',
                    'name' => 'CommandTimeout',
                    'caption' => 'Zeitlimit für Fahrzeugbefehle (Sekunden)',
                    'minimum' => 180,
                    'maximum' => 900
                ]
            ]
        ];

        return json_encode(
            $form,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }

    public function RequestApplicationAccessToken(): bool
    {
        $clientID = trim($this->ReadPropertyString('ClientID'));
        $clientSecret = trim($this->ReadPropertyString('ClientSecret'));

        if ($clientID === '' || $clientSecret === '') {
            $this->SendDebug(
                'Token',
                'ClientID oder ClientSecret fehlt.',
                0
            );
            return false;
        }

        $url = 'https://iam.smartcar.com/oauth2/token';

        $postData = http_build_query([
            'grant_type' => 'client_credentials',
            'client_id' => $clientID,
            'client_secret' => $clientSecret
        ]);

        $response = $this->HttpRequestRaw(
            'Token',
            'POST',
            $url,
            [
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json'
            ],
            $postData
        );

        if ($response === null) {
            return false;
        }

        if ($response['statusCode'] !== 200) {
            $this->SendDebug(
                'Token',
                'Fehler HTTP ' . $response['statusCode'],
                0
            );
            $this->SetStatus(202);
            return false;
        }

        $data = json_decode($response['body'], true);

        if (!is_array($data) || empty($data['access_token'])) {
            $this->SendDebug(
                'Token',
                'Ungültige Token-Antwort.',
                0
            );
            $this->SetStatus(202);
            return false;
        }

        $expiresIn = isset($data['expires_in'])
            ? (int)$data['expires_in']
            : 3600;

        $refreshIn = max(60, $expiresIn - 300);

        $this->WriteAttributeString(
            'ApplicationAccessToken',
            (string)$data['access_token']
        );

        $this->WriteAttributeInteger(
            'TokenExpiresAt',
            time() + $expiresIn
        );

        $this->SetTimerInterval(
            'TokenTimer',
            $refreshIn * 1000
        );

        $this->SendDebug(
            'Token',
            'Application Access Token gespeichert. Refresh in ' .
            $refreshIn .
            ' Sekunden.',
            0
        );

        $this->SetStatus(102);

        return true;
    }

    public function ForwardData(string $JSONString): string
    {
        $data = json_decode($JSONString, true);

        if (!is_array($data)) {
            return json_encode([
                'success' => false,
                'error' => 'Invalid JSON'
            ]);
        }

        $command = (string)($data['Command'] ?? '');

        switch ($command) {
            case 'LoadConnections':
                return json_encode(
                    $this->LoadConnections(),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );

            case 'BuildConnectURL':
                $url = $this->BuildConnectURL(
                    (string)($data['Mode'] ?? 'live'),
                    (string)($data['State'] ?? '')
                );

                $success = str_starts_with($url, 'https://');

                return json_encode([
                    'success' => $success,
                    'url' => $success ? $url : '',
                    'error' => $success ? '' : $url,
                    'flow' => 'authorize'
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            case 'BuildAuthorizationURL':
                $vehicleId = trim((string)($data['VehicleID'] ?? ''));
                $state = (string)($data['State'] ?? '');
                $mode = (string)($data['Mode'] ?? 'live');

                if ($vehicleId !== '') {
                    $url = $this->BuildReauthURL(
                        $vehicleId,
                        $state
                    );
                    $flow = 'reauthenticate';
                } else {
                    $url = $this->BuildConnectURL(
                        $mode,
                        $state
                    );
                    $flow = 'authorize';
                }

                $success = str_starts_with($url, 'https://');

                return json_encode([
                    'success' => $success,
                    'url' => $success ? $url : '',
                    'error' => $success ? '' : $url,
                    'flow' => $flow
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            case 'BuildReauthURL':
                $url = $this->BuildReauthURL(
                    (string)($data['VehicleID'] ?? ''),
                    (string)($data['State'] ?? '')
                );

                $success = str_starts_with($url, 'https://');

                return json_encode([
                    'success' => $success,
                    'url' => $success ? $url : '',
                    'error' => $success ? '' : $url,
                    'flow' => 'reauthenticate'
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            case 'GetVehicle':
                return json_encode(
                    $this->ApiGetVehicle(
                        (string)($data['VehicleID'] ?? ''),
                        (string)($data['UserID'] ?? '')
                    ),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );

            case 'GetSignals':
                return json_encode(
                    $this->ApiGetSignals(
                        (string)($data['VehicleID'] ?? ''),
                        (string)($data['UserID'] ?? '')
                    ),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );

            case 'GetSignal':
                return json_encode(
                    $this->ApiGetSignal(
                        (string)($data['VehicleID'] ?? ''),
                        (string)($data['SignalCode'] ?? ''),
                        (string)($data['UserID'] ?? '')
                    ),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );

            case 'SetNominalBatteryCapacity':
                return json_encode(
                    $this->ApiSetNominalBatteryCapacity(
                        trim((string)($data['VehicleID'] ?? '')),
                        trim((string)($data['UserID'] ?? '')),
                        $data['Capacity'] ?? null
                    ),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );

            case 'Command':
                return json_encode(
                    $this->ApiVehicleCommand(
                        (string)($data['VehicleID'] ?? ''),
                        (string)($data['Method'] ?? 'GET'),
                        (string)($data['Path'] ?? ''),
                        isset($data['Body'])
                            ? json_encode($data['Body'])
                            : '',
                        (string)($data['UserID'] ?? '')
                    ),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );

            case 'GetWebhookOverview':
                return json_encode(
                    $this->GetWebhookOverview(
                        (string)($data['VehicleID'] ?? ''),
                        (string)($data['UserID'] ?? '')
                    ),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );

            case 'SubscribeWebhook':
            case 'ReloadWebhook':
                return json_encode(
                    $this->CreateWebhookSubscription(
                        (string)($data['WebhookID'] ?? ''),
                        (string)($data['UserID'] ?? ''),
                        (string)($data['VehicleID'] ?? '')
                    ),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );

            case 'UnsubscribeWebhook':
                return json_encode(
                    $this->RemoveVehicleWebhookSubscriptions(
                        (string)($data['WebhookID'] ?? ''),
                        (string)($data['VehicleID'] ?? ''),
                        (string)($data['UserID'] ?? '')
                    ),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );

            default:
                return json_encode([
                    'success' => false,
                    'error' => 'Unknown command'
                ]);
        }
    }

    public function LoadConnections(): array
    {
        return $this->LoadConnectionsWithFilters([]);
    }

    private function LoadConnectionsWithFilters(array $filters): array
    {
        $token = $this->GetValidApplicationAccessToken();
        if ($token === '') {
            return [];
        }

        $allItems = [];
        $seenLinks = [];
        for ($page = 1; ; $page++) {
            $query = http_build_query($filters + ['page[size]' => 100, 'page[number]' => $page], '', '&', PHP_QUERY_RFC3986);
            $response = $this->HttpRequestRaw(
                'Connections',
                'GET',
                self::VEHICLE_API_URL . '/connections?' . $query,
                ['Authorization: Bearer ' . $token, 'Accept: application/json']
            );
            $data = json_decode($response['body'] ?? '', true);
            if (($response['statusCode'] ?? 0) !== 200 || !is_array($data['data'] ?? null)) {
                $this->SendDebug('Connections', 'Seite ' . $page . ' konnte nicht geladen werden.', 0);
                return [];
            }

            foreach ($data['data'] as $item) {
                if (is_array($item) && is_string($item['id'] ?? null) && $item['id'] !== '') {
                    $allItems[$item['id']] = $item;
                }
            }
            $next = $data['links']['next'] ?? null;
            if (!is_string($next) || $next === '') {
                break;
            }
            if (isset($seenLinks[$next])) {
                $this->SendDebug('Connections', 'Smartcar hat eine wiederholte Folgeseite geliefert.', 0);
                return [];
            }
            $seenLinks[$next] = true;
        }

        $connections = [];

        foreach ($allItems as $item) {
            $connectionId = (string)($item['id'] ?? '');

            $attributes = is_array($item['attributes'] ?? null)
                ? $item['attributes']
                : [];

            $vehicle = is_array($attributes['vehicle'] ?? null)
                ? $attributes['vehicle']
                : [];

            $vehicleId = (string)(
                $item['relationships']['vehicle']['data']['id']
                ?? ''
            );

            $userId = (string)(
                $item['relationships']['user']['data']['id']
                ?? ''
            );

            if (
                $connectionId === ''
                || $vehicleId === ''
            ) {
                continue;
            }

            $make = (string)($vehicle['make'] ?? '');
            $model = (string)($vehicle['model'] ?? '');
            $year = (string)($vehicle['year'] ?? '');

            $modeValue = (string)(
                $vehicle['mode']
                ?? ($attributes['mode'] ?? '')
            );

            $powertrainType = (string)(
                $vehicle['powertrainType']
                ?? ''
            );

            $caption = trim(
                $make . ' ' . $model . ' ' . $year
            );

            if ($caption === '') {
                $caption = $vehicleId;
            }

            $connections[] = [
                'connectionId' => $connectionId,
                'vehicleId' => $vehicleId,
                'userId' => $userId,
                'caption' => $caption,
                'make' => $make,
                'model' => $model,
                'year' => $year,
                'mode' => $modeValue,
                'powertrainType' => $powertrainType,
                'permissions' => $attributes['permissions'] ?? []
            ];
        }

        $this->SendDebug(
            'Connections/Merged',
            'Gesamt nach Zusammenführung: ' . count($connections),
            0
        );

        return $connections;
    }

    public function ApiGetVehicle(
        string $vehicleId,
        string $userId = ''
    ): array {
        return $this->ApiRequest(
            'GET',
            '/vehicles/' . rawurlencode($vehicleId),
            null,
            $userId
        );
    }

    public function ApiGetSignals(
        string $vehicleId,
        string $userId = ''
    ): array {
        return $this->ApiRequest(
            'GET',
            '/vehicles/' .
            rawurlencode($vehicleId) .
            '/signals',
            null,
            $userId
        );
    }

    public function ApiGetSignal(
        string $vehicleId,
        string $signalCode,
        string $userId = ''
    ): array {
        return $this->ApiRequest(
            'GET',
            '/vehicles/' .
            rawurlencode($vehicleId) .
            '/signals/' .
            rawurlencode($signalCode),
            null,
            $userId
        );
    }

    private function ApiSetNominalBatteryCapacity(string $vehicleId, string $userId, mixed $capacity): array
    {
        if ($vehicleId === '' || $userId === '') {
            return ['success' => false, 'error' => 'Die Fahrzeug- oder Benutzerzuordnung fehlt.'];
        }
        if ((!is_int($capacity) && !is_float($capacity)) || !is_finite($capacity) || $capacity <= 0) {
            return ['success' => false, 'error' => 'Die Batteriekapazität muss eine positive Zahl sein.'];
        }

        return $this->ApiRequest(
            'POST',
            '/vehicles/' . rawurlencode($vehicleId) . '/settings/tractionbattery-nominalcapacity',
            ['data' => ['attributes' => ['capacity' => $capacity]]],
            $userId
        );
    }

    public function ApiVehicleCommand(
        string $vehicleId,
        string $method,
        string $path,
        string $body = '',
        string $userId = ''
    ): array {
        $decodedBody = null;

        if ($body !== '') {
            $decoded = json_decode($body, true);

            if (is_array($decoded)) {
                $decodedBody = $decoded;
            }
        }

        $path = '/' . ltrim($path, '/');

        $timeout = max(180, min(900, $this->ReadPropertyInteger('CommandTimeout')));
        $deadline = hrtime(true) / 1e9 + $timeout;
        $result = $this->ApiRequest(
            $method,
            '/vehicles/' . rawurlencode($vehicleId) . $path,
            $decodedBody,
            $userId,
            $timeout
        );

        $status = $result['body']['data']['attributes']['status']['value'] ?? null;
        if (($result['statusCode'] ?? 0) === 202 && $status === 'PENDING') {
            $result = $this->PollCommandExecution($result, $deadline);
            $status = $result['body']['data']['attributes']['status']['value'] ?? null;
        }

        $result['commandStatus'] = is_string($status) ? $status : 'UNKNOWN';
        $result['success'] = !empty($result['success']) && $status === 'SUCCESS';
        return $result;
    }

    private function PollCommandExecution(array $result, float $deadline): array
    {
        $location = $this->GetResponseHeader($result, 'Location') ?? ($result['body']['data']['links']['self'] ?? '');
        if (!is_string($location) || !preg_match(
            '#^(?:https://vehicle\.api\.smartcar\.com)?/v3(/(?:command-executions|charge-schedule-executions)/[A-Za-z0-9_-]+)$#D',
            $location,
            $matches
        )) {
            $result['error'] = 'Missing or invalid Smartcar execution URL';
            return $result;
        }

        $executionPath = $matches[1];
        $requestId = $this->GetResponseHeader($result, 'X-Amzn-RequestId')
            ?? ($result['body']['data']['meta']['requestId'] ?? null);
        $delay = 5;

        while (true) {
            $retryAfter = $this->GetResponseHeader($result, 'Retry-After');
            if ($retryAfter !== null && preg_match('/^[0-9]+$/D', $retryAfter)) {
                $delay = max(1, (int)$retryAfter);
            }

            $remaining = (int)floor($deadline - hrtime(true) / 1e9);
            if ($delay >= $remaining) {
                $result['error'] = 'Smartcar command result is unknown: command timeout';
                return $result;
            }

            sleep($delay);
            $remaining = (int)floor($deadline - hrtime(true) / 1e9);
            if ($remaining < 1) {
                $result['error'] = 'Smartcar command result is unknown: command timeout';
                return $result;
            }

            $result = $this->ApiRequest('GET', $executionPath, null, '', min(30, $remaining));
            if (!$result['success']) {
                $statusCode = $result['statusCode'] ?? 0;
                if (
                    ($result['error'] ?? '') === 'No response'
                    || $statusCode === 429
                    || ($statusCode >= 500 && $statusCode < 600)
                ) {
                    continue;
                }
                return $result;
            }

            if ($requestId !== null && ($result['body']['data']['meta']['requestId'] ?? null) !== $requestId) {
                return [
                    'success' => false,
                    'statusCode' => $result['statusCode'],
                    'error' => 'Smartcar execution no longer identifies the original command'
                ];
            }

            if (($result['body']['data']['attributes']['status']['value'] ?? null) !== 'PENDING') {
                return $result;
            }
        }
    }

    private function GetResponseHeader(array $response, string $name): ?string
    {
        $prefix = $name . ':';
        foreach (array_reverse($response['headers'] ?? []) as $header) {
            if (strncasecmp($header, $prefix, strlen($prefix)) === 0) {
                return trim(substr($header, strlen($prefix)));
            }
        }

        return null;
    }

    private function ApiRequest(
        string $method,
        string $path,
        $body = null,
        string $userId = '',
        int $timeout = 30
    ): array {
        $token = $this->GetValidApplicationAccessToken();

        if ($token === '') {
            return [
                'success' => false,
                'error' => 'No application access token'
            ];
        }

        $url = self::VEHICLE_API_URL . $path;

        $headers = [
            'Authorization: Bearer ' . $token,
            'Accept: application/json'
        ];

        if ($userId !== '') {
            $headers[] =
                'sc-user-id: ' .
                $userId;
        }

        $content = null;

        if ($body !== null) {
            $headers[] =
                'Content-Type: application/json';

            $content = json_encode(
                $body,
                JSON_UNESCAPED_SLASHES |
                JSON_UNESCAPED_UNICODE
            );
        }

        $response = $this->HttpRequestRaw(
            'ApiRequest',
            $method,
            $url,
            $headers,
            $content,
            $timeout,
            false
        );

        if (is_array($response)) {
            $this->SendDebug(
                'ApiRequest/Headers',
                json_encode(
                    $response['headers'] ?? [],
                    JSON_UNESCAPED_SLASHES |
                    JSON_UNESCAPED_UNICODE
                ),
                0
            );
        }

        if ($response === null) {
            return [
                'success' => false,
                'error' => 'No response'
            ];
        }

        $decoded = json_decode(
            $response['body'],
            true
        );

        return [
            'success' =>
                $response['statusCode'] >= 200
                && $response['statusCode'] < 300,
            'statusCode' => $response['statusCode'],
            'headers' => $response['headers'],
            'body' =>
                is_array($decoded)
                    ? $decoded
                    : $response['body']
        ];
    }

    private function GetValidApplicationAccessToken(): string
    {
        $token = $this->ReadAttributeString(
            'ApplicationAccessToken'
        );

        $expiresAt = $this->ReadAttributeInteger(
            'TokenExpiresAt'
        );

        if (
            $token === ''
            || $expiresAt <= (time() + 120)
        ) {
            if (
                !$this->RequestApplicationAccessToken()
            ) {
                return '';
            }

            $token =
                $this->ReadAttributeString(
                    'ApplicationAccessToken'
                );
        }

        return $token;
    }

    private function HttpRequestRaw(
        string $context,
        string $method,
        string $url,
        array $headers,
        ?string $content = null,
        int $timeout = 30,
        bool $followRedirects = false
    ): ?array {
        $headerText =
            implode("\r\n", $headers) .
            "\r\n";

        $options = [
            'http' => [
                'method' => strtoupper($method),
                'header' => $headerText,
                'ignore_errors' => true,
                'timeout' => $timeout,
                'follow_location' => (int)$followRedirects
            ]
        ];

        if ($content !== null) {
            $options['http']['content'] =
                $content;
        }

        $this->SendDebug(
            $context,
            strtoupper($method) .
            ' ' .
            $url,
            0
        );

        $ctx =
            stream_context_create(
                $options
            );

        $body =
            @file_get_contents(
                $url,
                false,
                $ctx
            );

        $responseHeaders =
            $http_response_header ?? [];

        $statusCode =
            $this->ExtractStatusCode(
                $responseHeaders
            );

        if ($body === false) {
            $this->SendDebug(
                $context,
                'Keine Antwort. HTTP=' .
                $statusCode,
                0
            );
            return null;
        }

        $this->SendDebug(
            $context,
            'HTTP ' . $statusCode . ($context === 'Token' ? '' : ': ' . $body),
            0
        );

        return [
            'statusCode' => $statusCode,
            'headers' => $responseHeaders,
            'body' => $body
        ];
    }

    private function ExtractStatusCode(
        array $headers
    ): int {
        $statusCode = 0;
        foreach ($headers as $header) {
            if (
                preg_match(
                    '#HTTP/\d+(?:\.\d+)?\s+(\d+)#',
                    $header,
                    $m
                )
            ) {
                $statusCode = (int)$m[1];
            }
        }

        return $statusCode;
    }

    protected function ProcessHookData(): void
    {
        $method =
            $_SERVER['REQUEST_METHOD']
            ?? 'GET';

        $this->SendDebug('Webhook/Request', 'method=' . $method, 0);

        if ($method === 'GET') {
            $this->HandleConnectRedirect();
            return;
        }

        if ($method !== 'POST') {
            $this->SendDebug(
                'Webhook',
                'Nicht-POST empfangen.',
                0
            );

            http_response_code(200);
            echo 'OK';
            return;
        }

        $this->HandleWebhookPost(file_get_contents('php://input') ?: '');
    }

    private function HandleWebhookPost(string $raw): void
    {
        if (!$this->VerifyWebhookSignature($raw)) {
            http_response_code(401);
            echo 'Unauthorized';
            return;
        }

        $payload =
            json_decode(
                $raw,
                true
            );

        if (!is_array($payload)) {
            $this->SendDebug(
                'Webhook/Error',
                'Ungültiges JSON.',
                0
            );

            http_response_code(400);
            echo 'Bad Request';
            return;
        }

        $eventType =
            (string)(
                $payload['eventType']
                ?? ''
            );

        if ($eventType === 'VERIFY') {
            $this->HandleWebhookVerify($payload);
            return;
        }

        $vehicleId =
            (string)(
                $payload['vehicleId']
                ?? $payload['data']['vehicle']['id']
                ?? $payload['data']['vehicleId']
                ?? ''
            );

        $this->SendDebug(
            'Webhook/Event',
            json_encode([
                'eventType' => $eventType,
                'vehicleId' => $vehicleId,
                'eventId' =>
                    $payload['eventId']
                    ?? '',
                'meta' =>
                    $payload['meta']
                    ?? []
            ], JSON_UNESCAPED_SLASHES |
               JSON_UNESCAPED_UNICODE),
            0
        );

        switch ($eventType) {
            case 'VEHICLE_STATE':
                $triggers =
                    is_array(
                        $payload['triggers']
                        ?? null
                    )
                    ? $payload['triggers']
                    : (
                        is_array(
                            $payload['data']['triggers']
                            ?? null
                        )
                        ? $payload['data']['triggers']
                        : []
                    );

                $isFirstDelivery = false;

                foreach ($triggers as $trigger) {
                    if (
                        is_array($trigger)
                        && strtoupper(
                            (string)(
                                $trigger['type']
                                ?? ''
                            )
                        ) === 'FIRST_DELIVERY'
                    ) {
                        $isFirstDelivery = true;
                        break;
                    }
                }

                if ($isFirstDelivery) {
                    $this->SetTimerInterval('ConnectionRefreshTimer', 1000);
                }

                if ($vehicleId !== '') {
                    $this->DispatchVehicleStateToVehicle(
                        $vehicleId,
                        $payload
                    );
                } else {
                    $this->SendDebug(
                        'Webhook/VEHICLE_STATE',
                        'Keine VehicleID im Payload gefunden.',
                        0
                    );
                }

                http_response_code(200);
                echo 'ok';
                return;

            case 'VEHICLE_ERROR':
                $this->HandleVehicleErrorWebhook(
                    $payload
                );

                http_response_code(200);
                echo 'ok';
                return;

            default:
                $this->SendDebug(
                    'Webhook/UnknownEvent',
                    'Unbekannter eventType=' .
                    $eventType,
                    0
                );

                http_response_code(200);
                echo 'ok';
                return;
        }
    }

    private function HandleWebhookVerify(array $payload): void
    {
        $challenge = $payload['data']['challenge'] ?? $payload['challenge'] ?? null;
        $managementToken = trim($this->ReadPropertyString('ManagementToken'));
        if (!is_string($challenge) || $challenge === '' || $managementToken === '') {
            http_response_code(400);
            echo 'Bad Request';
            return;
        }

        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode(['challenge' => hash_hmac('sha256', $challenge, $managementToken)]);
    }

    private function VerifyWebhookSignature(
        string $raw
    ): bool {
        $managementToken =
            trim(
                $this->ReadPropertyString(
                    'ManagementToken'
                )
            );

        if ($managementToken === '') {
            $this->SendDebug(
                'Webhook/Signature',
                'ManagementToken fehlt.',
                0
            );
            return false;
        }

        $signature =
            $this->GetRequestHeader(
                'SC-Signature'
            )
            ?? $this->GetRequestHeader(
                'X-Smartcar-Signature'
            )
            ?? '';

        if ($signature === '') {
            $this->SendDebug(
                'Webhook/Signature',
                'Signatur-Header fehlt.',
                0
            );
            return false;
        }

        $calculated =
            hash_hmac(
                'sha256',
                $raw,
                $managementToken
            );

        if (
            !hash_equals(
                $calculated,
                trim($signature)
            )
        ) {
            $this->SendDebug('Webhook/Signature', 'Ungültige Signatur.', 0);
            return false;
        }

        $this->SendDebug(
            'Webhook/Signature',
            'OK',
            0
        );

        return true;
    }

    private function DispatchVehicleStateToVehicle(
        string $vehicleId,
        array $payload
    ): void {
        $instanceIds =
            @IPS_GetInstanceListByModuleID(
                self::VEHICLE_MODULE_ID
            );

        if (!is_array($instanceIds)) {
            return;
        }

        $payloadJson =
            json_encode(
                $payload,
                JSON_UNESCAPED_SLASHES |
                JSON_UNESCAPED_UNICODE
            );

        foreach ($instanceIds as $instanceId) {
            if ((int)(IPS_GetInstance($instanceId)['ConnectionID'] ?? 0) !== $this->InstanceID) {
                continue;
            }
            $eventUserId = (string)($payload['data']['user']['id'] ?? '');
            if ($eventUserId !== '' && (string)IPS_GetProperty($instanceId, 'UserID') !== $eventUserId) {
                continue;
            }
            $currentVehicleId =
                (string)@IPS_GetProperty(
                    $instanceId,
                    'VehicleID'
                );

            if (
                $currentVehicleId !==
                $vehicleId
            ) {
                continue;
            }

            $this->SendDebug(
                'Webhook/Dispatch',
                'Sende VEHICLE_STATE an Instanz ' .
                $instanceId,
                0
            );

            if (
                function_exists(
                    'SMCARV_ProcessWebhookSignals'
                )
            ) {
                SMCARV_ProcessWebhookSignals(
                    $instanceId,
                    $payloadJson
                );
            }

            return;
        }

        $this->SendDebug(
            'Webhook/Dispatch',
            'Keine Vehicle-Instanz für VehicleID ' .
            $vehicleId .
            ' gefunden.',
            0
        );
    }

    private function GetRequestHeader(
        string $name
    ): ?string {
        $target =
            strtolower($name);

        if (
            function_exists(
                'getallheaders'
            )
        ) {
            foreach (
                getallheaders()
                as $key => $value
            ) {
                if (
                    strtolower($key)
                    === $target
                ) {
                    return (string)$value;
                }
            }
        }

        $serverKey =
            'HTTP_' .
            strtoupper(
                str_replace(
                    '-',
                    '_',
                    $name
                )
            );

        if (
            isset(
                $_SERVER[$serverKey]
            )
        ) {
            return (string)
                $_SERVER[$serverKey];
        }

        return null;
    }

    public function BuildConnectURL(
        string $mode,
        string $state
    ): string {
        $applicationID =
            trim(
                $this->ReadPropertyString(
                    'ApplicationID'
                )
            );

        $redirectURI =
            $this->GetRedirectURI();

        if ($applicationID === '') {
            return
                'Fehler: Application ID für Smartcar Connect fehlt.';
        }

        if ($redirectURI === '') {
            return
                'Fehler: Redirect-/Webhook-URI fehlt.';
        }

        $mode =
            strtolower(
                trim($mode)
            );

        if ($mode !== 'simulated') {
            $mode = 'live';
        }

        $state = $this->CreateConnectState($this->ExtractVehicleIdFromVehicleAccessSyncState($state));
        if ($state === '') {
            return 'Fehler: Smartcar Connect konnte nicht vorbereitet werden.';
        }

        $query = [
            'response_type' => 'none',
            'application_id' => $applicationID,
            'redirect_uri' => $redirectURI,
            'state' => $state,
            'mode' => $mode
        ];

        $url =
            'https://connect.smartcar.com/oauth/authorize?' .
            http_build_query(
                $query,
                '',
                '&',
                PHP_QUERY_RFC3986
            );

        $this->SendDebug('ConnectURL/Build', 'Connect-Link erstellt.', 0);

        return $url;
    }

    public function BuildReauthURL(
        string $vehicleId,
        string $state
    ): string {
        $applicationID =
            trim(
                $this->ReadPropertyString(
                    'ApplicationID'
                )
            );

        $redirectURI =
            $this->GetRedirectURI();

        if ($applicationID === '') {
            return
                'Fehler: Application ID für Smartcar Connect fehlt.';
        }

        if ($redirectURI === '') {
            return
                'Fehler: Redirect-/Webhook-URI fehlt.';
        }

        $vehicleId =
            trim($vehicleId);

        if ($vehicleId === '') {
            return
                'Fehler: Vehicle ID fehlt.';
        }

        $state = $this->CreateConnectState($vehicleId);
        if ($state === '') {
            return 'Fehler: Smartcar Connect konnte nicht vorbereitet werden.';
        }

        $query = [
            'response_type'  => 'vehicle_id',
            'application_id' => $applicationID,
            'vehicle_id'     => $vehicleId,
            'redirect_uri'   => $redirectURI,
            'state'          => $state
        ];

        $url =
            'https://connect.smartcar.com/oauth/reauthenticate?' .
            http_build_query(
                $query,
                '',
                '&',
                PHP_QUERY_RFC3986
            );

        $this->SendDebug('ReauthURL/Build', 'Erneuter Connect-Link erstellt.', 0);

        return $url;
    }

    private function GetRedirectURI(): string
    {
        $redirectURI =
            trim(
                $this->ReadAttributeString(
                    'RedirectURI'
                )
            );

        if ($redirectURI !== '') {
            return $redirectURI;
        }

        $hookPath =
            '/hook/smartcar_' .
            $this->InstanceID;

        return
            $this->BuildSymconConnectURL(
                $hookPath
            );
    }

    private function BuildSymconConnectURL(
        string $hookPath
    ): string {
        if (
            $hookPath === ''
            || strpos(
                $hookPath,
                '/hook/'
            ) !== 0
        ) {
            $hookPath =
                '/hook/' .
                ltrim(
                    $hookPath,
                    '/'
                );
        }

        $this->SendDebug(
            'ConnectURL',
            'HookPath=' .
            $hookPath,
            0
        );

        $connectAddress = '';

        $ids =
            @IPS_GetInstanceListByModuleID(
                self::CONNECT_CONTROL_MODULE_ID
            );

        $this->SendDebug(
            'ConnectURL',
            'Connect-Instanzen=' .
            json_encode($ids),
            0
        );

        if (!empty($ids)) {
            if (
                function_exists(
                    'CC_GetUrl'
                )
            ) {
                $connectAddress =
                    @CC_GetUrl(
                        $ids[0]
                    );

                $this->SendDebug(
                    'ConnectURL',
                    'CC_GetUrl=' .
                    $connectAddress,
                    0
                );
            } elseif (
                function_exists(
                    'CC_GetURL'
                )
            ) {
                $connectAddress =
                    @CC_GetURL(
                        $ids[0]
                    );

                $this->SendDebug(
                    'ConnectURL',
                    'CC_GetURL=' .
                    $connectAddress,
                    0
                );
            } else {
                $this->SendDebug(
                    'ConnectURL',
                    'Weder CC_GetUrl noch CC_GetURL vorhanden.',
                    0
                );
            }
        }

        if (
            is_string($connectAddress)
            && $connectAddress !== ''
        ) {
            return
                rtrim(
                    $connectAddress,
                    '/'
                ) .
                $hookPath;
        }

        $this->SendDebug(
            'ConnectURL',
            'Keine Symcon-Connect-Adresse gefunden.',
            0
        );

        return '';
    }

    private function CreateConnectState(string $vehicleId): string
    {
        $lock = 'SmartcarConnectState_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            return '';
        }
        try {
            $state = bin2hex(random_bytes(24));
            $states = $this->ReadPendingConnectStates();
            $states[$state] = ['vehicleId' => $vehicleId, 'expires' => time() + 900];
            $this->WriteAttributeString('PendingConnectStates', json_encode(array_slice($states, -64, null, true)));
            return $state;
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function ReadPendingConnectStates(): array
    {
        $states = json_decode($this->ReadAttributeString('PendingConnectStates'), true);
        $now = time();
        return array_filter(is_array($states) ? $states : [], static fn(array $entry): bool => ($entry['expires'] ?? 0) > $now);
    }

    private function ConsumeConnectState(mixed $state): ?array
    {
        if (!is_string($state) || preg_match('/^[0-9a-f]{48}$/D', $state) !== 1) {
            return null;
        }
        $lock = 'SmartcarConnectState_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            return null;
        }
        try {
            $states = $this->ReadPendingConnectStates();
            $context = $states[$state] ?? null;
            unset($states[$state]);
            $this->WriteAttributeString('PendingConnectStates', json_encode($states));
            return $context;
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function HandleConnectRedirect(): void
    {
        $context = $this->ConsumeConnectState($_GET['state'] ?? null);
        if ($context === null) {
            $this->RenderConnectResult(400, 'Smartcar Connect konnte nicht bestätigt werden', 'Starte die Verbindung erneut aus IP-Symcon.');
            return;
        }

        $error = $_GET['error'] ?? '';
        if ($error !== '') {
            $description = $_GET['error_description'] ?? '';
            $this->RenderConnectResult(400, 'Smartcar Connect fehlgeschlagen', trim(
                (is_string($error) ? $error : '') . ' ' . (is_string($description) ? $description : '')
            ));
            return;
        }

        $userId = $_GET['user_id'] ?? $_GET['userId'] ?? '';
        $redirectVehicleId = $_GET['vehicle_id'] ?? $_GET['vehicleId'] ?? '';
        $vehicleId = $context['vehicleId'];
        if (!is_string($userId) || ($userId !== '' && preg_match('/^[A-Za-z0-9_-]+$/D', $userId) !== 1)
            || !is_string($redirectVehicleId) || ($vehicleId !== '' && $vehicleId !== $redirectVehicleId)) {
            $this->RenderConnectResult(400, 'Smartcar Connect fehlgeschlagen', 'Die Zuordnung des Rückrufs stimmt nicht mit der Anfrage überein.');
            return;
        }

        if ($vehicleId !== '' && !$this->RefreshVehicleConnection($vehicleId, $userId)) {
            $this->RenderConnectResult(502, 'Fahrzeugzugriff konnte nicht aktualisiert werden', 'Prüfe die Verbindung im Smartcar-Konfigurator.');
            return;
        }

        $this->SetTimerInterval('ConnectionRefreshTimer', 1000);
        $this->RenderConnectResult(200, 'Smartcar Connect abgeschlossen', $vehicleId === ''
            ? 'Deine Fahrzeugverbindungen findest du im Smartcar-Konfigurator.'
            : 'Die Fahrzeugverbindung und ihre Berechtigungen wurden aktualisiert.');
    }

    private function RenderConnectResult(int $status, string $title, string $message): void
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        echo '<!doctype html><html lang="de"><meta charset="utf-8"><title>Smartcar Connect</title><body>';
        echo '<h2>' . htmlspecialchars($title) . '</h2><p>' . htmlspecialchars($message) . '</p>';
        echo '<p>Du kannst dieses Fenster schließen und zu IP-Symcon zurückkehren.</p></body></html>';
    }

    private function ExtractVehicleIdFromVehicleAccessSyncState(string $state): string
    {
        if (preg_match('/^vehicle_access_sync_([0-9a-fA-F-]{36})_[0-9a-fA-F]+$/D', $state, $m)) {
            return $m[1];
        }
        return '';
    }

    private function RefreshVehicleConnection(string $vehicleId, string $userId): bool
    {
        if ($userId === '') {
            $instanceId = $this->FindVehicleInstanceByVehicleId($vehicleId);
            if ($instanceId > 0) {
                $userId = (string)IPS_GetProperty($instanceId, 'UserID');
            }
        }
        $filters = ['filter[vehicleId]' => $vehicleId];
        if ($userId !== '') {
            $filters['filter[userId]'] = $userId;
        }
        for ($attempt = 0; $attempt < 3; $attempt++) {
            foreach ($this->LoadConnectionsWithFilters($filters) as $connection) {
                if ($connection['vehicleId'] !== $vehicleId || ($userId !== '' && $connection['userId'] !== $userId)) {
                    continue;
                }
                $instanceId = $this->FindVehicleInstanceByVehicleId($vehicleId, $connection['userId']);
                if ($instanceId <= 0) {
                    return false;
                }
                $changed = false;
                foreach ([
                    'ConnectionID' => $connection['connectionId'],
                    'UserID' => $connection['userId'],
                    'Permissions' => json_encode($connection['permissions'])
                ] as $property => $value) {
                    if (IPS_GetProperty($instanceId, $property) !== $value) {
                        IPS_SetProperty($instanceId, $property, $value);
                        $changed = true;
                    }
                }
                if ($changed) {
                    IPS_ApplyChanges($instanceId);
                }
                return true;
            }
            if ($attempt < 2) {
                usleep(500000);
            }
        }
        return false;
    }

    public function RefreshConfiguratorAfterWebhook(): void
    {
        $this->SetTimerInterval('ConnectionRefreshTimer', 0);
        foreach (IPS_GetInstanceListByModuleID(self::CONFIGURATOR_MODULE_ID) as $instanceId) {
            if ((int)(IPS_GetInstance($instanceId)['ConnectionID'] ?? 0) === $this->InstanceID) {
                SMCARCFG_ReloadConfiguratorForm($instanceId);
            }
        }
    }

    private function GetWebhookOverview(string $vehicleId, string $userId): array
    {
        $vehicleId = trim($vehicleId);

        if ($vehicleId === '') {
            return ['success' => false, 'error' => 'VehicleID fehlt.', 'webhooks' => []];
        }

        $token = $this->GetValidApplicationAccessToken();
        if ($token === '') {
            return ['success' => false, 'error' => 'Kein gültiges Application Access Token.', 'webhooks' => []];
        }

        $headers = [
            'Authorization: Bearer ' . $token,
            'Accept: application/json'
        ];

        $webhookResponse = $this->HttpRequestRaw(
            'Webhook/ListWebhooks',
            'GET',
            'https://management.api.smartcar.com/v3/webhooks?page[size]=100',
            $headers
        );

        if ($webhookResponse === null || $webhookResponse['statusCode'] < 200 || $webhookResponse['statusCode'] >= 300) {
            return [
                'success' => false,
                'error' => 'Webhooks konnten nicht geladen werden.',
                'webhooks' => [],
                'response' => $webhookResponse
            ];
        }

        $subscriptionUrl =
            'https://management.api.smartcar.com/v3/subscriptions?' .
            http_build_query(
                [
                    'filter[vehicleId]' => $vehicleId,
                    'page[size]' => 100
                ] + ($userId === '' ? [] : ['filter[userId]' => $userId]),
                '',
                '&',
                PHP_QUERY_RFC3986
            );

        $subscriptionResponse = $this->HttpRequestRaw(
            'Webhook/ListVehicleSubscriptions',
            'GET',
            $subscriptionUrl,
            $headers
        );

        if ($subscriptionResponse === null || $subscriptionResponse['statusCode'] < 200 || $subscriptionResponse['statusCode'] >= 300) {
            return [
                'success' => false,
                'error' => 'Subscriptions des Fahrzeugs konnten nicht geladen werden.',
                'webhooks' => [],
                'response' => $subscriptionResponse
            ];
        }

        $webhookData = json_decode((string)$webhookResponse['body'], true);
        $subscriptionData = json_decode((string)$subscriptionResponse['body'], true);

        $webhooks = is_array($webhookData['data'] ?? null) ? $webhookData['data'] : [];
        $subscriptions = is_array($subscriptionData['data'] ?? null) ? $subscriptionData['data'] : [];

        $subscriptionsByWebhook = [];
        foreach ($subscriptions as $subscription) {
            if (!is_array($subscription)) {
                continue;
            }

            $webhookId = trim((string)(
                $subscription['relationships']['webhook']['data']['id']
                ?? $subscription['attributes']['webhookId']
                ?? ''
            ));
            $subscriptionId = trim((string)($subscription['id'] ?? ''));

            if ($webhookId === '' || $subscriptionId === '') {
                continue;
            }

            $subscriptionsByWebhook[$webhookId][] = $subscriptionId;
        }

        $result = [];
        foreach ($webhooks as $webhook) {
            if (!is_array($webhook)) {
                continue;
            }

            $webhookId = trim((string)($webhook['id'] ?? ''));
            if ($webhookId === '') {
                continue;
            }

            $attributes = is_array($webhook['attributes'] ?? null) ? $webhook['attributes'] : [];
            $signalCodes = [];

            foreach (['triggers', 'data'] as $signalSection) {
                $items = is_array($attributes[$signalSection] ?? null) ? $attributes[$signalSection] : [];
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $code = trim((string)($item['code'] ?? ''));
                    if ($code !== '') {
                        $signalCodes[$code] = true;
                    }
                }
            }

            $subscriptionIds = $subscriptionsByWebhook[$webhookId] ?? [];

            $result[] = [
                'id' => $webhookId,
                'name' => (string)($attributes['name'] ?? $webhookId),
                'isEnabled' => (bool)($attributes['isEnabled'] ?? false),
                'autoSubscribe' => (bool)($attributes['autoSubscribe'] ?? false),
                'callbackUri' => (string)($attributes['callbackUri'] ?? ''),
                'signals' => array_keys($signalCodes),
                'subscribed' => !empty($subscriptionIds),
                'subscriptionIds' => array_values($subscriptionIds)
            ];
        }

        usort($result, static function (array $a, array $b): int {
            return strcasecmp((string)$a['name'], (string)$b['name']);
        });

        return [
            'success' => true,
            'vehicleId' => $vehicleId,
            'webhooks' => $result
        ];
    }

    private function CreateWebhookSubscription(string $webhookId, string $userId, string $vehicleId): array
    {
        $webhookId = trim($webhookId);
        $userId = trim($userId);
        $vehicleId = trim($vehicleId);

        if ($webhookId === '' || $userId === '' || $vehicleId === '') {
            return ['success' => false, 'error' => 'WebhookID, UserID oder VehicleID fehlt.'];
        }

        $token = $this->GetValidApplicationAccessToken();
        if ($token === '') {
            return ['success' => false, 'error' => 'Kein gültiges Application Access Token.'];
        }

        $existingUrl =
            'https://management.api.smartcar.com/v3/subscriptions?' .
            http_build_query(
                [
                    'filter[vehicleId]' => $vehicleId,
                    'filter[webhookId]' => $webhookId,
                    'filter[userId]' => $userId,
                    'page[size]' => 100
                ],
                '',
                '&',
                PHP_QUERY_RFC3986
            );

        $existingResponse = $this->HttpRequestRaw(
            'Webhook/CheckSubscription',
            'GET',
            $existingUrl,
            [
                'Authorization: Bearer ' . $token,
                'Accept: application/json'
            ]
        );

        if ($existingResponse !== null && $existingResponse['statusCode'] >= 200 && $existingResponse['statusCode'] < 300) {
            $existingData = json_decode((string)$existingResponse['body'], true);
            if (!empty($existingData['data']) && is_array($existingData['data'])) {
                return [
                    'success' => true,
                    'alreadySubscribed' => true,
                    'webhookId' => $webhookId,
                    'vehicleId' => $vehicleId
                ];
            }
        }

        $body = json_encode([
            'data' => [
                'attributes' => [
                    'webhookId' => $webhookId,
                    'userId' => $userId,
                    'vehicleId' => $vehicleId
                ]
            ]
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $response = $this->HttpRequestRaw(
            'Webhook/CreateSubscription',
            'POST',
            'https://management.api.smartcar.com/v3/subscriptions',
            [
                'Authorization: Bearer ' . $token,
                'Accept: application/json',
                'Content-Type: application/json'
            ],
            $body
        );

        $ok = $response !== null && $response['statusCode'] >= 200 && $response['statusCode'] < 300;

        return [
            'success' => $ok,
            'webhookId' => $webhookId,
            'vehicleId' => $vehicleId,
            'statusCode' => $response['statusCode'] ?? 0,
            'body' => $response['body'] ?? '',
            'error' => $ok ? '' : 'Smartcar konnte die Webhook-Zuordnung nicht anlegen.'
        ];
    }

    private function RemoveVehicleWebhookSubscriptions(string $webhookId, string $vehicleId, string $userId = ''): array
    {
        $webhookId = trim($webhookId);
        $vehicleId = trim($vehicleId);
        $userId = trim($userId);

        if ($webhookId === '' || $vehicleId === '' || $userId === '') {
            return ['success' => false, 'error' => 'WebhookID, UserID oder VehicleID fehlt.'];
        }

        $token = $this->GetValidApplicationAccessToken();
        if ($token === '') {
            return ['success' => false, 'error' => 'Kein gültiges Application Access Token.'];
        }

        $filters = [
            'filter[vehicleId]' => $vehicleId,
            'filter[webhookId]' => $webhookId,
            'filter[userId]' => $userId,
            'page[size]' => 100
        ];

        $listUrl =
            'https://management.api.smartcar.com/v3/subscriptions?' .
            http_build_query($filters, '', '&', PHP_QUERY_RFC3986);

        $listResponse = $this->HttpRequestRaw(
            'Webhook/ListSubscriptionsForDelete',
            'GET',
            $listUrl,
            [
                'Authorization: Bearer ' . $token,
                'Accept: application/json'
            ]
        );

        if ($listResponse === null || $listResponse['statusCode'] < 200 || $listResponse['statusCode'] >= 300) {
            return ['success' => false, 'error' => 'Subscriptions konnten nicht geladen werden.'];
        }

        $listData = json_decode((string)$listResponse['body'], true);
        $subscriptions = is_array($listData['data'] ?? null) ? $listData['data'] : [];
        $deleted = [];

        foreach ($subscriptions as $subscription) {
            if (!is_array($subscription)) {
                continue;
            }
            $subscriptionId = trim((string)($subscription['id'] ?? ''));
            if ($subscriptionId === '') {
                continue;
            }

            $deleteResponse = $this->HttpRequestRaw(
                'Webhook/DeleteSubscription',
                'DELETE',
                'https://management.api.smartcar.com/v3/subscriptions/' . rawurlencode($subscriptionId),
                [
                    'Authorization: Bearer ' . $token,
                    'Accept: application/json'
                ]
            );

            $deleteOk = $deleteResponse !== null && $deleteResponse['statusCode'] >= 200 && $deleteResponse['statusCode'] < 300;
            $deleted[] = [
                'subscriptionId' => $subscriptionId,
                'success' => $deleteOk,
                'statusCode' => $deleteResponse['statusCode'] ?? 0
            ];

            if (!$deleteOk) {
                return [
                    'success' => false,
                    'error' => 'Subscription konnte nicht entfernt werden.',
                    'deleted' => $deleted
                ];
            }
        }

        return [
            'success' => true,
            'webhookId' => $webhookId,
            'vehicleId' => $vehicleId,
            'deleted' => $deleted,
            'wasSubscribed' => !empty($subscriptions)
        ];
    }

    private function FindVehicleInstanceByVehicleId(string $vehicleId, string $userId = ''): int
    {
        $instanceIds =
            @IPS_GetInstanceListByModuleID(
                self::VEHICLE_MODULE_ID
            );

        if (!is_array($instanceIds)) {
            return 0;
        }

        foreach ($instanceIds as $instanceId) {
            if ((int)(IPS_GetInstance($instanceId)['ConnectionID'] ?? 0) === $this->InstanceID
                && (string)IPS_GetProperty($instanceId, 'VehicleID') === $vehicleId
                && ($userId === '' || in_array(IPS_GetProperty($instanceId, 'UserID'), ['', $userId], true))) {
                return (int)$instanceId;
            }
        }

        return 0;
    }

    private function HandleVehicleErrorWebhook(
        array $payload
    ): void {
        $data =
            is_array(
                $payload['data']
                ?? null
            )
            ? $payload['data']
            : [];

        $vehicleId =
            (string)(
                $payload['vehicleId']
                ?? $data['vehicle']['id']
                ?? $data['vehicleId']
                ?? ''
            );

        $err =
            $data['error']
            ?? (
                $data['errors'][0]
                ?? $data
            );

        if (!is_array($err)) {
            $err = [];
        }

        $this->SendDebug(
            'VEHICLE_ERROR',
            json_encode([
                'eventId' =>
                    $payload['eventId']
                    ?? '',
                'vehicleId' =>
                    $vehicleId,
                'type' =>
                    $err['type']
                    ?? '',
                'code' =>
                    $err['code']
                    ?? '',
                'description' =>
                    $err['description']
                    ?? (
                        $err['message']
                        ?? ''
                    ),
                'requestId' =>
                    $err['requestId']
                    ?? (
                        $err['requestID']
                        ?? ''
                    ),
                'docURL' =>
                    $err['docURL']
                    ?? (
                        $err['docUrl']
                        ?? ''
                    ),
                'resolution' =>
                    $err['resolution']
                    ?? null,
                'meta' =>
                    $payload['meta']
                    ?? []
            ], JSON_UNESCAPED_SLASHES |
               JSON_UNESCAPED_UNICODE),
            0
        );
    }
}
