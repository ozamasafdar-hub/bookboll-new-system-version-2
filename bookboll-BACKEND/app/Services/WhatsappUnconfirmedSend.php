<?php

namespace App\Services;

/** A send without an observable outcome cannot be counted as delivered or failed. */
class WhatsappUnconfirmedSend extends \RuntimeException
{
}
