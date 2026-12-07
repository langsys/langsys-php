<?php

namespace Langsys\SDK\Tests\Mock;

use Langsys\SDK\Config;
use Langsys\SDK\Http\HttpClient;

/**
 * Mock HTTP client for testing without making real API calls.
 */
class MockHttpClient extends HttpClient
{
    /**
     * @var array Queued responses keyed by "METHOD:endpoint"
     */
    protected $responses = [];

    /**
     * @var array Default responses for any endpoint
     */
    protected $defaultResponses = [];

    /**
     * @var array Recorded requests
     */
    protected $requests = [];

    /**
     * @var callable[] Scripted answers keyed by "METHOD:endpoint"
     */
    protected $answers = [];

    /**
     * Create a mock HTTP client.
     *
     * @param Config|null $config
     */
    public function __construct($config = null)
    {
        if ($config === null) {
            $config = new Config([
                'api_key' => 'test-api-key',
                'project_id' => 'test-project-id',
            ]);
        }
        parent::__construct($config);
    }

    /**
     * Queue a response for a specific endpoint.
     *
     * @param string $method HTTP method (GET, POST)
     * @param string $endpoint Endpoint pattern (can include wildcards)
     * @param array $response Response data
     * @return $this
     */
    public function setResponse($method, $endpoint, array $response)
    {
        $key = strtoupper($method) . ':' . $endpoint;
        $this->responses[$key] = $response;
        return $this;
    }

    /**
     * Set a default response for any unmatched endpoint.
     *
     * @param string $method HTTP method
     * @param array $response Response data
     * @return $this
     */
    public function setDefaultResponse($method, array $response)
    {
        $this->defaultResponses[strtoupper($method)] = $response;
        return $this;
    }

    /**
     * Script the whole answer of an endpoint, status and headers included, as
     * a conditional read sees it. $answer is given the recorded request, whose
     * `if_none_match` is the ETag it named, and returns
     * ['status' => int, 'headers' => [name => value], 'data' => array].
     * For a POST it receives the request and returns the response body.
     *
     * @param string $method
     * @param string $endpoint
     * @param callable $answer
     * @return $this
     */
    public function answerWith($method, $endpoint, callable $answer)
    {
        $this->answers[strtoupper($method) . ':' . $endpoint] = $answer;
        return $this;
    }

    /**
     * Answer a catalog read as the API does when it can revalidate: $catalog
     * with $etag, or `304 Not Modified` to a read that names $etag.
     *
     * @param array $catalog
     * @param string|null $etag Null for an API that sends no ETag
     * @param array $headers More response headers, on either answer
     * @return $this
     */
    public function serveCatalog(array $catalog, $etag, array $headers = [])
    {
        return $this->answerWith('GET', 'translations', function (array $request) use ($catalog, $etag, $headers) {
            if ($etag !== null) {
                $headers['ETag'] = $etag;
            }

            return $etag !== null && isset($request['if_none_match']) && $request['if_none_match'] === $etag
                ? ['status' => 304, 'headers' => $headers, 'data' => []]
                : ['status' => 200, 'headers' => $headers, 'data' => ['data' => $catalog]];
        });
    }

    /**
     * Get all recorded requests.
     *
     * @return array
     */
    public function getRequests()
    {
        return $this->requests;
    }

    /**
     * Get the last request made.
     *
     * @return array|null
     */
    public function getLastRequest()
    {
        if (empty($this->requests)) {
            return null;
        }
        return $this->requests[count($this->requests) - 1];
    }

    /**
     * Clear all recorded requests.
     *
     * @return $this
     */
    public function clearRequests()
    {
        $this->requests = [];
        return $this;
    }

    /**
     * Override GET request to return mocked response.
     *
     * @param string $endpoint
     * @param array $params
     * @return array
     */
    public function get($endpoint, array $params = [])
    {
        $request = [
            'method' => 'GET',
            'endpoint' => $endpoint,
            'params' => $params,
        ];
        if ($this->ifNoneMatch !== null) {
            $request['if_none_match'] = $this->ifNoneMatch;
        }
        $this->requests[] = $request;

        if (isset($this->answers['GET:' . $endpoint])) {
            $answer = call_user_func($this->answers['GET:' . $endpoint], $request);
            $this->lastAnswer = [
                'status' => $answer['status'],
                'headers' => array_change_key_case($answer['headers'], CASE_LOWER),
            ];

            return $answer['data'];
        }

        return $this->findResponse('GET', $endpoint);
    }

    /**
     * Override POST request to return mocked response.
     *
     * @param string $endpoint
     * @param array $data
     * @return array
     */
    public function post($endpoint, array $data = [])
    {
        $this->requests[] = [
            'method' => 'POST',
            'endpoint' => $endpoint,
            'data' => $data,
        ];

        if (isset($this->answers['POST:' . $endpoint])) {
            return call_user_func($this->answers['POST:' . $endpoint], end($this->requests));
        }

        return $this->findResponse('POST', $endpoint);
    }

    /**
     * Find a matching response for the endpoint.
     *
     * @param string $method
     * @param string $endpoint
     * @return array
     */
    protected function findResponse($method, $endpoint)
    {
        $method = strtoupper($method);

        // Try exact match first
        $key = $method . ':' . $endpoint;
        if (isset($this->responses[$key])) {
            return $this->responses[$key];
        }

        // Try pattern matching (for endpoints with IDs)
        foreach ($this->responses as $pattern => $response) {
            if (strpos($pattern, $method . ':') !== 0) {
                continue;
            }

            $patternEndpoint = substr($pattern, strlen($method) + 1);

            // Convert pattern to regex (replace * with .*)
            $regex = '/^' . str_replace(['/', '*'], ['\/', '.*'], $patternEndpoint) . '$/';
            if (preg_match($regex, $endpoint)) {
                return $response;
            }
        }

        // Return default response for method if set
        if (isset($this->defaultResponses[$method])) {
            return $this->defaultResponses[$method];
        }

        // Return empty success response
        return ['status' => true, 'data' => []];
    }
}
