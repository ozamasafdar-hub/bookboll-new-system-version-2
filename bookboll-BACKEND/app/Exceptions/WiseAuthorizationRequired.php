<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class WiseAuthorizationRequired extends HttpException
{
    public function __construct()
    {
        parent::__construct(502, 'Wise requires additional authorization for this request.');
    }
}
