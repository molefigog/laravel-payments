<?php

namespace Molefigog\Payments\Gateways;

use Exception;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use phpseclib4\Crypt\PublicKeyLoader;
use Throwable;

class MpesaClient
{


    public const BASE_DOMAIN = 'https://openapi.m-pesa.com';

    public const TRANSACT_TYPE = [
        'c2b' => [
            'name' => 'Consumer 2 Business',
            'url' => 'c2bPayment/singleStage/',
            'encryptSessionKey' => true,
            'rules' => [],
        ],
        'b2c' => [
            'name' => 'Business 2 Consumer',
            'url' => 'b2cPayment/',
            'encryptSessionKey' => true,
            'rules' => [],
        ],
        'b2b' => [
            'name' => 'Business 2 Business',
            'url' => 'b2bPayment/',
            'encryptSessionKey' => true,
            'rules' => [],
        ],
        'rt' => [
            'name' => 'Reverse Transaction',
            'url' => 'reversal/',
            'encryptSessionKey' => true,
            'rules' => [],
        ],
        'query' => [
            'name' => 'Query Transaction Status',
            'url' => 'queryTransactionStatus/',
            'encryptSessionKey' => true,
            'rules' => [],
        ],
        'ddc' => [
            'name' => 'Direct Debits create',
            'url' => 'directDebitCreation/',
            'encryptSessionKey' => true,
            'rules' => [],
        ],
        'ddp' => [
            'name' => 'Direct Debits payment',
            'url' => 'directDebitPayment/',
            'encryptSessionKey' => false,
        ],
    ];

    protected array $options;

    protected Client $client;

    protected ?string $sessionToken = null;

    public function __construct(array $options, ?Client $client = null)
    {
        if (! array_key_exists('api_key', $options) || $options['api_key'] === null || $options['api_key'] === '') {
            throw new InvalidArgumentException('api_key is required');
        }

        if (! array_key_exists('public_key', $options) || $options['public_key'] === null || $options['public_key'] === '') {
            throw new InvalidArgumentException('public_key is required');
        }

        $options['client_options'] = $options['client_options'] ?? [];
        $options['persistent_session'] = (bool) ($options['persistent_session'] ?? false);
        $options['service_provider_code'] = $options['service_provider_code'] ?? null;
        $options['country'] = $options['country'] ?? null;
        $options['currency'] = $options['currency'] ?? null;
        $options['market'] = $options['market'] ?? 'vodacomLES';

        $this->options = $options;
        $this->client = $this->makeClient($this->options, $client);
    }

    public function setPublicKey(string $publicKey): self
    {
        $this->options['public_key'] = $publicKey;

        return $this;
    }

    public function setApiKey(string $apiKey): self
    {
        $this->options['api_key'] = $apiKey;

        return $this;
    }

    public function setSessionToken(?string $sessionToken): self
    {
        $this->sessionToken = $sessionToken;

        return $this;
    }

    protected function makeClient(array $options, ?Client $client = null): Client
    {
        $env = $options['env'] ?? null;
        $apiUrl = ($env === 'sandbox')
            ? self::BASE_DOMAIN . '/sandbox'
            : self::BASE_DOMAIN . '/openapi';

        $market = $options['market'] ?? 'vodacomLES';
        $apiUrl .= "/ipg/v2/{$market}/";

        return ($client instanceof Client)
            ? $client
            : new Client(array_merge([
                'http_errors' => false,
                'base_uri' => $apiUrl,
                'headers' => [
                    'Accept' => 'application/json',
                    'Origin' => '*',
                ],
            ], $options['client_options']));
    }

    protected function normalizePublicKey(string $key): string
    {
        $normalized = str_replace(["\r\n", '\n'], "\n", trim($key));

        if (! str_contains($normalized, '-----BEGIN ') && ! str_contains($normalized, 'PUBLIC KEY')) {
            $lines = chunk_split(preg_replace('/\s+/', '', $normalized) ?? '', 64, "\n");
            $normalized = "-----BEGIN PUBLIC KEY-----\n" . trim($lines) . "\n-----END PUBLIC KEY-----";
        }

        return $normalized;
    }

    public function encryptKey($key): string
    {
        $pem = $this->normalizePublicKey((string) $this->options['public_key']);
        $pKey = PublicKeyLoader::load($pem);

        $encrypted = '';
        if (! openssl_public_encrypt((string) $key, $encrypted, $pKey)) {
            throw new Exception('Unable to encrypt M-Pesa key with public key.');
        }

        return base64_encode($encrypted);
    }

    public function getSession(): array
    {
        $response = $this->client->get(
            'getSession/',
            ['headers' => ['Authorization' => "Bearer {$this->encryptKey($this->options['api_key'])}"]]
        );

        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true);

        if (! is_array($decoded)) {
            return [
                '_http_status' => $status,
                '_raw' => mb_substr(trim(strip_tags((string) $response->getBody())), 0, 300),
            ];
        }

        if (! isset($decoded['output_ResponseCode'])) {
            $decoded['_http_status'] = $status;
        }

        return $decoded;
    }

    protected function getSessionToken($session = null): string
    {
        if ($session) {
            return (string) $session;
        }

        if ($this->options['persistent_session'] === true && $this->sessionToken) {
            return $this->sessionToken;
        }

        $resSession = $this->getSession();

        Log::info('M-Pesa Session Response', $resSession);
        Log::info('M-Pesa Session Token: ' . ($resSession['output_SessionID'] ?? 'NO TOKEN'));

        if (isset($resSession['output_ResponseCode'])) {
            if ($resSession['output_ResponseCode'] === 'INS-0' && ! empty($resSession['output_SessionID'])) {
                if ($this->options['persistent_session'] === true) {
                    $this->sessionToken = $resSession['output_SessionID'];
                }

                return (string) $resSession['output_SessionID'];
            }

            $responseCode = $resSession['output_ResponseCode'];
            $responseDesc = $resSession['output_ResponseDesc'] ?? 'Error Processing Request';

            throw new Exception($responseDesc, is_numeric($responseCode) ? (int) $responseCode : 0);
        }

        throw new Exception('Unexpected response structure: ' . json_encode($resSession));
    }

    protected function makeRequestData(array $data): array
    {
        $data['input_ServiceProviderCode'] = $data['input_ServiceProviderCode'] ?? $this->options['service_provider_code'];
        $data['input_Country'] = $data['input_Country'] ?? $this->options['country'];
        $data['input_Currency'] = $data['input_Currency'] ?? $this->options['currency'];

        return $data;
    }

    protected function decodeResponse($response): array
    {
        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true);

        if (! is_array($decoded)) {
            return [
                '_http_status' => $status,
                '_raw' => mb_substr(trim(strip_tags((string) $response->getBody())), 0, 300),
            ];
        }

        if (! isset($decoded['output_ResponseCode'])) {
            $decoded['_http_status'] = $status;
        }

        return $decoded;
    }

    public function query(array $data, $session = null): array
    {
        $sessionToken = $this->getSessionToken($session);
        $transData = $this->makeRequestData($data);
        $token = $this->encryptKey($sessionToken);

        Log::info('QTS Request Data:', $transData);

        $response = $this->client->get(
            self::TRANSACT_TYPE['query']['url'],
            [
                'query' => $transData,
                'headers' => [
                    'Authorization' => "Bearer {$token}",
                    'Content-Type' => 'application/json',
                ],
            ]
        );

        $responseData = $this->decodeResponse($response);

        Log::info('QTS Response:', $responseData);

        return $responseData;
    }

    public function c2b(array $data, $session = null): array
    {
        $sessionToken = $this->getSessionToken($session);
        $transData = $this->makeRequestData($data);
        $token = $this->encryptKey($sessionToken);

        $response = $this->client->post(self::TRANSACT_TYPE['c2b']['url'], [
            'json' => $transData,
            'headers' => ['Authorization' => "Bearer {$token}"],
        ]);

        $responseData = $this->decodeResponse($response);

        Log::info('Response from c2b API:', $responseData);

        return $responseData;
    }

    public function b2c(array $data, $session = null): array
    {
        $url = self::TRANSACT_TYPE['b2c']['url'];

        try {
            $sessionToken = $this->getSessionToken($session);
            $token = $this->encryptKey($sessionToken);
            $transData = $this->makeRequestData($data);

            $response = $this->client->post($url, [
                'json' => $transData,
                'headers' => ['Authorization' => "Bearer {$token}"],
            ]);

            $responseData = $this->decodeResponse($response);

            Log::info('Response from b2c API:', [
                'url' => $url,
                'response' => $responseData,
            ]);

            return $responseData;
        } catch (Throwable $e) {
            Log::error('B2C API request failed: ' . $e->getMessage(), [
                'url' => $url,
                'data' => $data,
                'session' => $session,
            ]);

            return ['error' => 'Request failed'];
        }
    }

    public function b2b(array $data, $session = null): array
    {
        $sessionToken = $this->getSessionToken($session);
        $token = $this->encryptKey($sessionToken);
        $transData = $this->makeRequestData($data);

        $response = $this->client->post(self::TRANSACT_TYPE['b2b']['url'], [
            'json' => $transData,
            'headers' => ['Authorization' => "Bearer {$token}"],
        ]);

        return $this->decodeResponse($response);
    }

    public function reverse(array $data, $session = null): array
    {
        $sessionToken = $this->getSessionToken($session);
        $token = $this->encryptKey($sessionToken);
        $transData = $this->makeRequestData($data);

        $response = $this->client->put(self::TRANSACT_TYPE['rt']['url'], [
            'json' => $transData,
            'headers' => [
                'Authorization' => "Bearer {$token}",
                'Content-Type' => 'application/json',
            ],
        ]);

        return $this->decodeResponse($response);
    }

    public function debit_create(array $data, $session = null): array
    {
        $sessionToken = $this->getSessionToken($session);
        $token = $this->encryptKey($sessionToken);
        $transData = $this->makeRequestData($data);

        $response = $this->client->post(self::TRANSACT_TYPE['ddc']['url'], [
            'json' => $transData,
            'headers' => ['Authorization' => "Bearer {$token}"],
        ]);

        return $this->decodeResponse($response);
    }

    public function debit_payment(array $data, $session = null): array
    {
        $sessionToken = $this->getSessionToken($session);
        $transData = $this->makeRequestData($data);

        $response = $this->client->post(self::TRANSACT_TYPE['ddp']['url'], [
            'json' => $transData,
            'headers' => ['Authorization' => "Bearer {$sessionToken}"],
        ]);

        return $this->decodeResponse($response);
    }
}
