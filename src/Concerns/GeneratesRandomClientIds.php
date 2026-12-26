<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Concerns;

/**
 * Provides common methods used to generate random client ids.
 *
 * @package PhpMqtt\Client\Concerns
 */
trait GeneratesRandomClientIds
{
    /**
     * Generates a random client id in the form of an md5 hash.
     */
    protected function generateRandomClientId(): string
    {
        return substr(string: md5(uniqid((string) random_int(min: 0, max: PHP_INT_MAX), true)), offset: 0, length: 20);
    }
}
