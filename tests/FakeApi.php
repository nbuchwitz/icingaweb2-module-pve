<?php

namespace Icinga\Module\Pve\Tests;

use Exception;
use Icinga\Module\Pve\Api;

/**
 * Api with canned responses instead of HTTP requests
 */
class FakeApi extends Api
{
    /** @var array Response data by "method url", exceptions are thrown */
    private $responses;

    public function __construct(array $responses)
    {
        parent::__construct('pve.example.com', 8006, 'pve', 'icinga');
        $this->responses = $responses;
    }

    protected function request($method, $url, $body = [], $additionalHeaders = [])
    {
        $key = "$method $url";
        if (! array_key_exists($key, $this->responses)) {
            throw new Exception("Got 501: $key");
        }

        if ($this->responses[$key] instanceof Exception) {
            throw $this->responses[$key];
        }

        return $this->responses[$key];
    }
}
