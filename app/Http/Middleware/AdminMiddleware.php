<?php

namespace App\Http\Middleware;

class AdminMiddleware extends GuardMiddleware
{
    protected string $guard = 'admin';
}
