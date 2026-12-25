<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * The MQTT 5 retain handling options of a subscription.
 *
 * @package PhpMqtt\Client
 */
enum RetainHandling: int
{
    case SEND_ALWAYS = 0;
    case SEND_IF_NEW = 1;
    case DO_NOT_SEND = 2;
}
