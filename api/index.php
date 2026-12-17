<?php

use App\Support\VercelRuntime;

require_once __DIR__.'/../app/Support/VercelRuntime.php';

VercelRuntime::normalizeRequestGlobals();

// Teruskan seluruh request Vercel Serverless Function ke front-controller Laravel
require __DIR__.'/../public/index.php';
