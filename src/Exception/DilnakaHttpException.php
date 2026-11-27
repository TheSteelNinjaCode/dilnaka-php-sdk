<?php

declare(strict_types=1);

namespace Dilnaka\Exception;

/**
 * The request never got an HTTP answer: DNS, connection, TLS or timeout.
 */
class DilnakaHttpException extends DilnakaException
{
}
