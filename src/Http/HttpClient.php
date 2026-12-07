<?php

namespace Langsys\SDK\Http;

use Langsys\SDK\Config;
use Langsys\SDK\Exception\ApiException;
use Langsys\SDK\Exception\AuthenticationException;
use Langsys\SDK\Exception\ConfigurationException;
use Langsys\SDK\Exception\ValidationException;
use Langsys\SDK\Log\LoggerInterface;
use Langsys\SDK\Log\NullLogger;

/**
 * cURL-based HTTP client for the Langsys API.
 * Compatible with PHP 5.6 through 8.4+.
 */
class HttpClient
{
    /**
     * @var Config
     */
    protected $config;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * What every request sends in `X-Langsys-Capabilities`. It changes the
     * catalog the API answers, so a cached catalog is keyed by it.
     */
    const CAPABILITIES = 'icu';

    /**
     * @var int
     */
    protected $timeout = 30;

    /**
     * The ETag the conditional read in progress sends as `If-None-Match`.
     *
     * @var string|null
     */
    protected $ifNoneMatch = null;

    /**
     * The status and response headers of the last answer request() read,
     * header names lower-cased.
     *
     * @var array|null
     */
    protected $lastAnswer = null;

    /**
     * Create a new HttpClient instance.
     *
     * @param Config $config
     * @param LoggerInterface $logger
     */
    public function __construct(Config $config, $logger = null)
    {
        $this->config = $config;
        $this->logger = $logger !== null ? $logger : new NullLogger();
    }

    /**
     * Set the request timeout.
     *
     * @param int $timeout
     * @return $this
     */
    public function setTimeout($timeout)
    {
        $this->timeout = (int) $timeout;
        return $this;
    }

    /**
     * Make a GET request.
     *
     * @param string $endpoint
     * @param array $params
     * @return array
     * @throws ApiException
     * @throws AuthenticationException
     * @throws ValidationException
     */
    public function get($endpoint, array $params = [])
    {
        $url = $this->buildUrl($endpoint, $params);
        return $this->request('GET', $url);
    }

    /**
     * Make a GET request that may be answered `304 Not Modified`.
     *
     * Sends $etag, when it is one, as `If-None-Match`, byte for byte, and
     * answers the status and the response headers beside the decoded body. A
     * 304 has no body, so its `data` is empty.
     *
     * The read goes through get(), so a client that replaces get() - a test
     * double, an app's own transport - answers here as a plain 200 with no
     * headers: an answer that carries nothing to revalidate.
     *
     * @param string $endpoint
     * @param array $params
     * @param string|null $etag The ETag that came with the answer the caller holds
     * @return array{status: int, headers: array<string, string>, data: array}
     * @throws ApiException
     * @throws AuthenticationException
     * @throws ValidationException
     */
    public function getConditional($endpoint, array $params = [], $etag = null)
    {
        $this->ifNoneMatch = self::isEntityTag($etag) ? $etag : null;
        $this->lastAnswer = null;

        try {
            $data = $this->get($endpoint, $params);
            $answer = $this->lastAnswer;
        } finally {
            $this->ifNoneMatch = null;
            $this->lastAnswer = null;
        }

        return [
            'status' => $answer !== null ? $answer['status'] : 200,
            'headers' => $answer !== null ? $answer['headers'] : [],
            'data' => $data,
        ];
    }

    /**
     * Whether a value can be kept and sent back as an ETag: visible ASCII
     * only, and no longer than an ETag is. That leaves out a control
     * character, which would end the header line, and a byte outside ASCII,
     * which a cache that stores JSON cannot hold, so it would cost the
     * catalog beside it its place in the cache. Nothing else is read out of
     * it; the value is opaque.
     *
     * @param mixed $value
     * @return bool
     */
    public static function isEntityTag($value)
    {
        return is_string($value)
            && strlen($value) <= 1024
            && preg_match('/^[\x21-\x7E]+$/D', $value) === 1;
    }

    /**
     * Make a POST request.
     *
     * @param string $endpoint
     * @param array $data
     * @return array
     * @throws ApiException
     * @throws AuthenticationException
     * @throws ValidationException
     */
    public function post($endpoint, array $data = [])
    {
        $url = $this->buildUrl($endpoint);
        return $this->request('POST', $url, $data);
    }

    /**
     * Build the full URL for an endpoint.
     *
     * @param string $endpoint
     * @param array $params
     * @return string
     */
    protected function buildUrl($endpoint, array $params = [])
    {
        $url = $this->config->getApiUrl() . '/' . ltrim($endpoint, '/');

        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }

        return $url;
    }

    /**
     * Get the default headers for requests.
     *
     * `X-Langsys-Capabilities: icu` asks for raw ICU MessageFormat. Langsys turns a
     * flat phrase into a plural or select in the target locales that need one, and
     * without the header the API flattens it to one form (a plural to the form its
     * language uses for a handful of things, `many` in Russian, `other` in Spanish),
     * so a count of 1 would render that form ("Tienes 1 mensajes nuevos."). The Interpolator
     * formats ICU, so every request asks for it.
     *
     * @return array
     */
    protected function getHeaders()
    {
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Langsys-Capabilities: ' . self::CAPABILITIES,
        ];

        if ($this->config->hasApiKey()) {
            $headers[] = 'X-Authorization: ' . $this->config->getApiKey();
        }

        return $headers;
    }

    /**
     * Execute an HTTP request.
     *
     * @param string $method
     * @param string $url
     * @param array|null $data
     * @return array
     * @throws ApiException
     * @throws AuthenticationException
     * @throws ValidationException
     */
    protected function request($method, $url, $data = null)
    {
        // A client without an API key or project id sends nothing, by any
        // route (WIRE-4), including the resources a Client exposes.
        if (!$this->config->hasApiKey() || !$this->config->hasProjectId()) {
            throw new ConfigurationException('Cannot call the Langsys API: the client is not configured. Set LANGSYS_API_KEY and LANGSYS_PROJECT_ID, or pass them to the constructor.');
        }

        $startTime = microtime(true);

        // Encode POST body and track size
        $postBody = null;
        $postBodySize = 0;
        if ($method === 'POST' && $data !== null) {
            $postBody = json_encode($data);
            $postBodySize = strlen($postBody);
        }

        $logContext = [
            'method' => $method,
            'url' => $url,
        ];
        if ($postBodySize > 0) {
            $logContext['request_body_size'] = $postBodySize;
        }

        $this->logger->debug('API request starting', $logContext);

        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        $headers = $this->getHeaders();
        if ($method === 'GET' && $this->ifNoneMatch !== null) {
            $headers[] = 'If-None-Match: ' . $this->ifNoneMatch;
        }

        $responseHeaders = [];
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $line) use (&$responseHeaders) {
            $responseHeaders = self::withHeaderLine($responseHeaders, $line);

            return strlen($line);
        });

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            if ($postBody !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $postBody);
            }
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        $errno = curl_errno($ch);

        curl_close($ch);

        $durationMs = round((microtime(true) - $startTime) * 1000, 2);

        if ($errno) {
            $errorContext = [
                'method' => $method,
                'url' => $url,
                'error' => $error,
                'errno' => $errno,
                'http_code' => $httpCode,
                'duration_ms' => $durationMs,
            ];
            if ($postBody !== null) {
                $errorContext['payload'] = $postBody;
            }
            $this->logger->error('API request failed', $errorContext);
            throw new ApiException('cURL error: ' . $error, $errno);
        }

        // Log based on status code
        if ($httpCode >= 400) {
            $errorContext = [
                'method' => $method,
                'url' => $url,
                'status_code' => $httpCode,
                'duration_ms' => $durationMs,
                'response_body' => $this->truncateResponseBody($response),
            ];
            if ($postBody !== null) {
                $errorContext['payload'] = $postBody;
            }
            $this->logger->error('API request error', $errorContext);
        } elseif ($httpCode === 304 && $method === 'GET' && $this->ifNoneMatch !== null) {
            $this->logger->info('API request not modified', [
                'method' => $method,
                'url' => $url,
                'status_code' => $httpCode,
                'duration_ms' => $durationMs,
            ]);
        } elseif ($httpCode >= 300) {
            $this->logger->warning('API request redirect', [
                'method' => $method,
                'url' => $url,
                'status_code' => $httpCode,
                'duration_ms' => $durationMs,
            ]);
        } else {
            $this->logger->info('API request completed', [
                'method' => $method,
                'url' => $url,
                'status_code' => $httpCode,
                'duration_ms' => $durationMs,
            ]);
        }

        $this->lastAnswer = ['status' => (int) $httpCode, 'headers' => $responseHeaders];

        return $this->handleResponse($response, $httpCode);
    }

    /**
     * The response headers read so far, with one more line of the response
     * taken in. Names are lower-cased. A status line starts the headers again,
     * so those kept are the final answer's own, not an interim `100
     * Continue`'s.
     *
     * @param array<string, string> $headers
     * @param string $line
     * @return array<string, string>
     */
    protected static function withHeaderLine(array $headers, $line)
    {
        if (strncasecmp($line, 'HTTP/', 5) === 0) {
            return [];
        }

        $colon = strpos($line, ':');
        if ($colon !== false) {
            $headers[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
        }

        return $headers;
    }

    /**
     * Truncate response body for logging.
     *
     * @param string $body
     * @param int $maxLength
     * @return string
     */
    protected function truncateResponseBody($body, $maxLength = 1000)
    {
        if ($body === false || $body === null) {
            return '';
        }
        if (strlen($body) <= $maxLength) {
            return $body;
        }
        return substr($body, 0, $maxLength) . '... (truncated)';
    }

    /**
     * Handle the API response.
     *
     * @param string $response
     * @param int $httpCode
     * @return array
     * @throws ApiException
     * @throws AuthenticationException
     * @throws ValidationException
     */
    protected function handleResponse($response, $httpCode)
    {
        $body = is_string($response) ? trim($response) : '';

        if ($body === '') {
            // Some endpoints answer 204 with no content-type and a zero-length
            // body. Decoding that unconditionally raises a parse error on a
            // SUCCESSFUL response, so branch on the status before parsing.
            $data = [];

            if ($httpCode >= 200 && $httpCode < 300) {
                return $data;
            }

            return $this->raiseForStatus($data, $httpCode);
        }

        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new ApiException(
                'Failed to parse JSON response: ' . json_last_error_msg(),
                $httpCode
            );
        }

        return $this->raiseForStatus($data, $httpCode);
    }

    /**
     * Raise the exception matching an error status, or return the payload.
     *
     * Shared by the parsed and empty-body paths so an error status produces the
     * same exception type either way - an empty-bodied 401 is still an
     * authentication failure, not a parse failure.
     *
     * @param mixed $data Decoded payload, or [] when the body was empty
     * @param int $httpCode
     * @return array
     * @throws ApiException
     * @throws AuthenticationException
     * @throws ValidationException
     */
    protected function raiseForStatus($data, $httpCode)
    {
        if ($httpCode === 401) {
            throw new AuthenticationException($this->errorMessage($data, 'Unauthorized'), $data);
        }

        if ($httpCode === 422) {
            $errors = [];

            if (is_array($data) && isset($data['errors']) && is_array($data['errors'])) {
                $errors = $data['errors'];
            } elseif (is_array($data) && isset($data['error']) && is_array($data['error']) && isset($data['error']['errors']) && is_array($data['error']['errors'])) {
                $errors = $data['error']['errors'];
            }

            throw new ValidationException($this->errorMessage($data, 'Validation failed'), $errors, $data);
        }

        if ($httpCode >= 400) {
            throw new ApiException($this->errorMessage($data, 'API error'), $httpCode, $data);
        }

        return $data;
    }

    /**
     * The human-readable message of an error body.
     *
     * The langsys error envelope carries `error` as an object with its own
     * `message` (MSG-1); older bodies carry `error` as the text itself. Reading
     * `error` as text alone handed an array to the exception on the newer shape,
     * which is a TypeError instead of the API error it was reporting.
     *
     * @param mixed $data
     * @param string $default
     * @return string
     */
    protected function errorMessage($data, $default)
    {
        if (!is_array($data) || !isset($data['error'])) {
            return $default;
        }

        if (is_string($data['error'])) {
            return $data['error'];
        }

        if (is_array($data['error']) && isset($data['error']['message']) && is_string($data['error']['message'])) {
            return $data['error']['message'];
        }

        return $default;
    }
}
