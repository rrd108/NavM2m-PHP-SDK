<?php

declare(strict_types=1);

namespace Rrd108\NavM2m;

use Ramsey\Uuid\Uuid;

class NavM2m
{
    private array $client;
    private string $mode;
    private string $API_URL;
    private $xsdFile = __DIR__ . '/../resources/schema.xsd';
    private $sandboxApiUrl = 'https://m2m-dev.nav.gov.hu/rest-api/1.1/';
    private $productionApiUrl = 'https://m2m.nav.gov.hu/rest-api/1.1/';
    private $sandboxAdozoApiUrl = 'https://m2m-dev.nav.gov.hu/rest-api/1.0/';
    private $productionAdozoApiUrl = 'https://m2m.nav.gov.hu/rest-api/1.0/';
    private $endpoints = [
        'addFile' => 'NavM2mCommon/filestoreUploadService/File',
        'createDocument' => 'NavM2mDocument/documentService/Document',
        'createToken' => 'NavM2mCommon/tokenService/Token',
        'getDocument' => 'NavM2mDocument/documentService/Document',
        'getFileStatus' => 'NavM2mDocument/filestoreDownloadService/File',
        'userActivation' => 'NavM2mCommon/userregistrationService/Activation',
        'updateDocument' => 'NavM2mDocument/documentService/Document',
        'userNonce' => 'NavM2mCommon/userregistrationService/Nonce',
        'getEgyszerusitettFoglalkoztatas' => 'NavM2mAdozo/adozoService/EgyszerusitettFoglalkoztatas',
        'getEgyszerusitettFoglalkoztatasFoglalkoztatottLista' => 'NavM2mAdozo/adozoService/EgyszerusitettFoglalkoztatasFoglalkoztatottLista',
    ];
    private $logger = false;
    private $loggerCallback = null;

    public function __construct(
        string $mode = 'sandbox',
        array $client,
        bool $logger = false,
        callable $loggerCallback = null,
        private int $timeout = 30,
        private int $connectTimeout = 10,
    ) {
        if (!$client['id'] || !$client['secret']) {
            throw new \Exception("Client ID, client secret, username and password are required");
        }

        $this->client = $client;
        $this->mode = $mode;
        $this->API_URL = $mode == 'production' ? $this->productionApiUrl : $this->sandboxApiUrl;

        $this->logger = $logger;
        $this->loggerCallback = $loggerCallback;
        $this->log('NavM2m:constructor initialized in ' . $this->mode . ' mode');
    }

    /**
     * @return array{
     *     id: string,
     *     password: string,
     *     signingKeyFirstPart: string,
     *     nonce: string
     * }
     */
    public function getInactiveUser(string $temporaryUserApiKey): array
    {
        $this->log('NavM2m:getInactiveUser Getting inactive user with temporary user API key: ' . $temporaryUserApiKey);
        $data = explode('-', $temporaryUserApiKey);
        return [
            'name' => $data[0],
            'password' => $data[1],
            'signingKeyFirstPart' => $data[2],
            'nonce' => $data[3],
        ];
    }

    /**
     * @return array{
     *     accessToken?: string,
     *     expires?: int,
     *     resultMessage?: string,
     *     resultCode: 'TOKEN_CREATION_SUCCESSFUL' 
     *      | 'TOKEN_CREATION_FAILED' 
     *      | 'OTHER_ERROR'
     * }
     */
    public function createToken(array $user): array
    {
        $endpoint = $this->API_URL . $this->endpoints['createToken'];

        $data = [
            'clientId' => $this->client['id'],
            'clientSecret' => $this->client['secret'],
            'username' => $user['name'],
            'password' => $user['password']
        ];

        return $this->sendRequest(
            type: 'POST',
            endpoint: $endpoint,
            data: $data,
            messageId: $this->generateMessageId()
        );
    }

    private function generateMessageId(): string
    {
        return Uuid::uuid4()->toString();
    }

    private function executeCurl(array $options): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, $this->withTimeouts($options));
        $response = curl_exec($ch);

        if (curl_errno($ch)) {
            throw new \Exception("Curl error: " . curl_error($ch));
        }

        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200) {
            throw new \Exception("HTTP error: {$httpCode} Response: {$response}");
        }

        return json_decode($response, true);
    }

    /**
     * Seconds a request may take, and its connection; NAV sometimes hangs, and curl would wait forever.
     */
    protected function withTimeouts(array $options): array
    {
        return $options + [
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
        ];
    }

    protected function sendRequest(string $type, string $endpoint, array $data, string $messageId, string $accessToken = null, string $correlationId = null): array
    {
        if ($type != 'POST' && $type != 'PATCH') {
            throw new \Exception("Invalid request type: " . $type);
        }

        $this->log("  NavM2m:sendRequest Sending {$type} request to {$endpoint}");

        $headers = [
            'Accept: application/json',
            'messageId: ' . $messageId
        ];

        if ($correlationId) {
            $headers[] = 'correlationId: ' . $correlationId;
        }

        if ($accessToken) {
            $headers[] = 'Authorization: Bearer ' . $accessToken;
        }

        if (isset($data['fileContent'])) {
            $requestBody = $data['fileContent'];
            $headers[] = 'Content-Type: application/xml';
        }
        if (!isset($data['fileContent'])) {
            $requestBody = json_encode(['requestData' => $data]);
            $headers[] = 'Content-Type: application/json';
        }
        $this->log('  NavM2m:sendRequest headers: ' . json_encode($headers));
        $this->log('  NavM2m:sendRequest request body: ' . json_encode($requestBody));

        $options = [
            CURLOPT_URL => $endpoint,
            CURLOPT_CUSTOMREQUEST => $type,
            CURLOPT_POSTFIELDS => $requestBody,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
        ];

        $result = $this->executeCurl($options);
        $this->log("  NavM2m:sendRequest Received {$type} response from {$endpoint}: " . json_encode($result));
        return $result;
    }

    protected function get(string $endpoint, string $messageId, string $accessToken = null, string $correlationId = null): array
    {
        $this->log('  NavM2m:get Sending GET request to ' . $endpoint);

        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json',
            'messageId: ' . $messageId
        ];

        if ($correlationId) {
            $headers[] = 'correlationId: ' . $correlationId;
        }

        $this->log('  NavM2m:get Headers: ' . json_encode($headers));

        $options = [
            CURLOPT_URL => $endpoint,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true
        ];

        $result = $this->executeCurl($options);
        $this->log('  NavM2m:get Received GET response from ' . $endpoint . ': ' . json_encode($result));
        return $result;
    }

    /**
     * @return array{
     *     token: array{
     *         accessToken?: string,
     *         expires?: int,
     *         resultMessage?: string,
     *         resultCode: 'ACTIVATE_USER_REGISTRATION_SUCCESSFUL' 
     *          | 'INVALID_SIGNATURE' 
     *          | 'USER_REGISTRATION_ALREADY_ACTIVATED' 
     *          | 'OTHER_ERROR'
     *     },
     *     signatureKey: string
     * }
     */
    public function activateUser(array $user, string $accessToken): array
    {
        $this->log('NavM2m:activateUser Activating user with nonce: ' . $user['nonce']);
        $endpoint = $this->API_URL . $this->endpoints['userNonce'];

        $data = ['nonce' => $user['nonce']];

        $response = $this->sendRequest(
            type: 'POST',
            endpoint: $endpoint,
            data: $data,
            messageId: $this->generateMessageId(),
            accessToken: $accessToken
        );

        if (!isset($response['signatureKeySecondPart'])) {
            throw new \Exception('Signature key second part not received');
        }
        $this->log('NavM2m:activateUser Signature key second part received: ' . $response['signatureKeySecondPart']);

        $signatureKey = $user['signingKeyFirstPart'] . $response['signatureKeySecondPart'];
        $this->log('NavM2m:activateUser Signature key: ' . $signatureKey);

        $endpoint = $this->API_URL . $this->endpoints['userActivation'];
        $messageId = $this->generateMessageId();
        $data = ['signature' => $this->generateSignature(
            messageId: $messageId,
            data: '',
            signatureKey: $signatureKey,
        )];
        $response = $this->sendRequest(
            type: 'POST',
            endpoint: $endpoint,
            data: $data,
            messageId: $messageId,
            accessToken: $accessToken
        );
        $this->log('NavM2m:activateUser Received response from ' . $endpoint . ': ' . json_encode($response));
        $this->log('NavM2m:activateUser Successfull user activation');

        $token = $this->createToken($user);
        $this->log('NavM2m:activateUser New token: ' . json_encode($token));
        return ['token' => $token, 'signatureKey' => $signatureKey];
    }

    /**
     * @return array{
     *     fileId?: string,
     *     correlationId?: string,
     *     virusScanResultCode: 'PASSED' 
     *      | 'FAILED' 
     *      | 'WAITING' 
     *      | 'OTHER_ERROR',
     *     resultCode: 'UPLOAD_SUCCESS' 
     *      | 'HASH_FAILURE' 
     *      | 'OTHER_ERROR',
     *     resultMessage?: string,
     * }
     */
    public function addFile(string $file, string $signatureKey, string $accessToken): array
    {
        $this->log('NavM2m:addFile Adding file: ' . $file);
        if (!file_exists($file)) {
            throw new \Exception("A {$file} fájl nem található!");
        }

        if (!$this->isValidXML($file, $this->xsdFile)) {
            throw new \Exception("A {$file} fájl nem valid bizonylat XML!");
        }

        $fileContent = $this->getXmlContent($file);
        $fileHash = hash('sha256', $fileContent);
        $messageId = $this->generateMessageId();
        $correlationId = $this->generateMessageId();

        $signature = $this->generateSignature(
            messageId: $messageId,
            data: $fileHash,
            signatureKey: $signatureKey,
        );

        $data = ['fileContent' => $fileContent];

        $endpoint = $this->API_URL . $this->endpoints['addFile'] . '?sha256hash=' . $fileHash . '&signature=' . $signature;

        $response = $this->sendRequest(
            type: 'POST',
            endpoint: $endpoint,
            data: $data,
            messageId: $messageId,
            correlationId: $correlationId,
            accessToken: $accessToken
        );

        $response['correlationId'] = $correlationId;

        return $response;
    }

    /**
     * @return array{
     *     retentionTime: string,
     *     resultCode: 'PASSED' 
     *      | 'FAILED' 
     *      | 'WAITING' 
     *      | 'OTHER_ERROR',
     *     resultMessage?: string,
     * }
     */
    public function getFileStatus(string $fileId, string $accessToken): array
    {
        $this->log('NavM2m:getFileStatus for ' . $fileId);
        $endpoint = $this->API_URL . $this->endpoints['getFileStatus'] . '?fileId=' . $fileId;
        return $this->get(
            endpoint: $endpoint,
            messageId: $this->generateMessageId(),
            accessToken: $accessToken
        );
    }

    /**
     * @return array{
     *     documentStatus: 'UNDER_PREVALIDATION' 
     *      | 'PREVALIDATION_ERROR' 
     *      | 'UNDER_VALIDATION' 
     *      | 'VALIDATION_ERROR' 
     *      | 'VALIDATED' 
     *      | 'UNDER_SUBMIT' 
     *      | 'SUBMIT_ERROR' 
     *      | 'SUBMITTED',
     *     errors: string,
     *     resultCode: 'CREATE_DOCUMENT_SUCCESS' 
     *      | 'UNKNOWN_FILE_ID' 
     *      | 'FILE_ID_ALREADY_USED' 
     *      | 'UNSUCCESSFUL_VALIDATION' 
     *      | 'INVALID_SENDER' 
     *      | 'INVALID_TAXPAYER' 
     *      | 'SENDER_HAS_NO_RIGHT' 
     *      | 'INVALID_DOCUMENT_TYPE' 
     *      | 'INVALID_DOCUMENT_VERSION' 
     *      | 'FILE_CONTAINS_VIRUS' 
     *      | 'INVALID_SIGNATURE' 
     *      | 'OTHER_ERROR',
     *     resultMessage: string,
     * }
     */
    public function createDocument(string $fileId, string $signatureKey, string $accessToken, string $correlationId = null): array
    {
        $this->log('NavM2m:createDocument Creating document for ' . $fileId);
        $endpoint = $this->API_URL . $this->endpoints['createDocument'];

        $messageId = $this->generateMessageId();
        $signature = $this->generateSignature(
            messageId: $messageId,
            data: $fileId,
            signatureKey: $signatureKey,
        );

        $data = [
            'documentFileId' => $fileId,
            'signature' => $signature
        ];

        $result = $this->sendRequest(
            type: 'POST',
            endpoint: $endpoint,
            data: $data,
            messageId: $messageId,
            correlationId: $correlationId,
            accessToken: $accessToken
        );
        return $result;
    }

    /**
     * @return array{
     *     arrivalNumber?: string,
     *     documentStatus?: 'UNDER_PREVALIDATION' 
     *      | 'PREVALIDATION_ERROR' 
     *      | 'UNDER_VALIDATION' 
     *      | 'VALIDATION_ERROR' 
     *      | 'VALIDATED' 
     *      | 'UNDER_SUBMIT' 
     *      | 'SUBMIT_ERROR' 
     *      | 'SUBMITTED',
     *     resultCode: 'UPDATE_DOCUMENT_SUCCESS' 
     *      | 'UNKNOWN_FILE_ID' 
     *      | 'STATUS_CHANGE_NOT_ENABLED' 
     *      | 'SUBMIT_ERROR' 
     *      | 'TOO_BIG_KR_FILE' 
     *      | 'INVALID_SENDER' 
     *      | 'INVALID_TAXPAYER' 
     *      | 'SENDER_HAS_NO_RIGHT' 
     *      | 'INVALID_DOCUMENT_TYPE' 
     *      | 'INVALID_DOCUMENT_VERSION' 
     *      | 'INVALID_SIGNATURE' 
     *      | 'OTHER_ERROR',
     *     resultMessage?: string,
     * }
     */
    public function updateDocument(string $fileId, string $signatureKey, string $accessToken, string $correlationId = null): array
    {
        $this->log('NavM2m:updateDocument Updating document for ' . $fileId);
        $endpoint = $this->API_URL . $this->endpoints['updateDocument'];
        $messageId = $this->generateMessageId();
        $signature = $this->generateSignature(
            messageId: $messageId,
            data: $fileId,
            signatureKey: $signatureKey,
        );
        $data = [
            'documentFileId' => $fileId,
            'signature' => $signature,
            "documentStatus" => "UNDER_SUBMIT"
        ];
        return $this->sendRequest(
            type: 'PATCH',
            endpoint: $endpoint,
            data: $data,
            messageId: $messageId,
            accessToken: $accessToken
        );
    }

    /**
     * @return array{
     *     arrivalNumber?: string,
     *     documentFileId?: string,
     *     errors?: string,
     *     documentStatus?: 'UNDER_PREVALIDATION' 
     *      | 'PREVALIDATION_ERROR' 
     *      | 'UNDER_VALIDATION' 
     *      | 'VALIDATION_ERROR' 
     *      | 'VALIDATED' 
     *      | 'UNDER_SUBMIT' 
     *      | 'SUBMIT_ERROR' 
     *      | 'SUBMITTED',
     *     resultCode: 'GET_DOCUMENT_SUCCESS' 
     *      | 'UNKNOWN_FILE_ID' 
     *      | 'OTHER_ERROR',
     *     resultMessage?: string
     * }
     */
    public function getDocument(string $fileId, string $accessToken, string $correlationId = null): array
    {
        $this->log('NavM2m:getDocument Getting document for ' . $fileId);
        $endpoint = $this->API_URL . $this->endpoints['getDocument'] . '/' . $fileId;
        return $this->get(
            endpoint: $endpoint,
            messageId: $this->generateMessageId(),
            accessToken: $accessToken,
            correlationId: $correlationId
        );
    }

    public function getEgyszerusitettFoglalkoztatas(
        string $taxId,
        string $employeeName,
        string $insuredInHungary,
        string $signatureKey,
        string $accessToken,
        ?string $tajNumber = null
    ): array {
        $messageId = $this->generateMessageId();
        $signature = $this->generateSignature(
            messageId: $messageId,
            data: '',
            signatureKey: $signatureKey,
        );

        $adozoApiUrl = $this->mode === 'production' ? $this->productionAdozoApiUrl : $this->sandboxAdozoApiUrl;
        $url = $adozoApiUrl . $this->endpoints['getEgyszerusitettFoglalkoztatas'] . '/' . $taxId
            . '?signature=' . $signature
            . '&foglalkoztatottNeve=' . urlencode($employeeName)
            . '&foglalkoztatottMasholBiztositott=' . $insuredInHungary;

        if ($tajNumber !== null) {
            $url .= '&foglalkoztatottTajSzama=' . $tajNumber;
        }

        return $this->get(
            endpoint: $url,
            messageId: $messageId,
            accessToken: $accessToken
        );
    }

    public function getEgyszerusitettFoglalkoztatasFoglalkoztatottLista(
        string $employerTaxId,
        int $targetYear,
        string $signatureKey,
        string $accessToken,
    ): array {
        $messageId = $this->generateMessageId();
        $signature = $this->generateSignature(
            messageId: $messageId,
            data: '',
            signatureKey: $signatureKey,
        );

        $adozoApiUrl = $this->mode === 'production' ? $this->productionAdozoApiUrl : $this->sandboxAdozoApiUrl;
        $url = $adozoApiUrl . $this->endpoints['getEgyszerusitettFoglalkoztatasFoglalkoztatottLista'] . '/' . $employerTaxId
            . '?signature=' . $signature
            . '&targyEv=' . $targetYear;

        return $this->get(
            endpoint: $url,
            messageId: $messageId,
            accessToken: $accessToken
        );
    }

    protected function isValidXML(string $xmlFile, string $schemaFile): bool
    {
        libxml_use_internal_errors(true);

        $dom = new \DOMDocument();
        $isValid = $dom->load($xmlFile);

        $isValid = $dom->schemaValidate($schemaFile);

        if (!$isValid) {
            $errors = libxml_get_errors();
            $errorMessages = [];
            foreach ($errors as $error) {
                $errorMessages[] = sprintf(
                    'Line %d: %s',
                    $error->line,
                    trim($error->message)
                );
            }
            libxml_clear_errors();

            $this->log('XML Validation errors: ' . implode('; ', $errorMessages));
            return false;
        }

        libxml_use_internal_errors(false);
        return true;
    }

    private function getXmlContent(string $file): string
    {
        $xmlContent = file_get_contents($file);
        $encoding = mb_detect_encoding($xmlContent, null, true);
        $this->log('NavM2m:getXmlContent Detected encoding: ' . $encoding);
        return $xmlContent;
    }


    protected function generateSignature(string $messageId, string $data, string $signatureKey): string
    {
        $timestamp = $this->getCurrentUTCTimestamp();
        $signatureData = $messageId . $timestamp . $data . $signatureKey;
        $this->log('  NavM2m:generateSignature Signature data: ' . $signatureData);
        return strtoupper(base64_encode(hash('sha256', $signatureData, true)));
    }

    // UTC - approx valid for 1 minute, after that it will result with "invalid signature"
    protected function getCurrentUTCTimestamp(): string
    {
        return gmdate('YmdHis');
    }

    private function log(string $message)
    {
        if ($this->logger) {
            $message = str_replace('\\', '', $message);
            $message = preg_replace('/"accessToken":"[a-zA-Z0-9+=\/]+"/', '"accessToken":"*ACCESS_TOKEN*"', $message);
            $message = preg_replace('/"Authorization: Bearer [a-zA-Z0-9+=\/]+"/m', '"Authorization: *AUTHORIZATION_TOKEN*"', $message);

            if (is_callable($this->loggerCallback)) {
                return call_user_func($this->loggerCallback, $message);
            }

            echo date('Y-m-d H:i:s') . ' 👉 ' . $message . "\n";
        }
    }
}
