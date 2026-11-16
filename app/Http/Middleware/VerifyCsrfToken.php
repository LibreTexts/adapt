<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken as Middleware;

class VerifyCsrfToken extends Middleware
{
    /**
     * The URIs that should be excluded from CSRF verification.
     *
     * @var array
     */
    protected $except = [
        //a Canvas admin confirming the sync permissions from an emailed link: the URL is signed instead
        //(CanvasSyncAdminController), and the web group has no session to hold a CSRF token
        'canvas-sync/admin-confirm/*',
    ];
}
