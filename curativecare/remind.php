<?php
/* Sends the exercise reminders that are due. The web host runs this every 5 minutes (hPanel, Cron Jobs).
   It cannot be opened from the internet, and it prints two numbers, nothing about any patient. */
if (isset($_SERVER['REQUEST_METHOD']) || isset($_SERVER['REMOTE_ADDR'])) { http_response_code(404); exit; }
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
if (!is_file(dirname(dirname(__DIR__)) . '/curativecare-data/owner.php') && !is_file(__DIR__ . '/private-data/owner.php')) { echo "The clinic's records were not found from here.\n"; exit(1); }
define('CC_TIMER', 1);
require __DIR__ . '/api.php';
