<?php

// Composer's autoloader maps Paymenter\Extensions\ to extensions/, as in
// Paymenter itself. Only the framework-free classes (Support/) are loaded in
// the tests; the extension class needs a running Paymenter.
require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/FakeTransport.php';
