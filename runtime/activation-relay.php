<?php
declare(strict_types=1);
// Loaded only by MAIN's fixed router entry after bootstrap/autoload/constants.
$body=(string)file_get_contents('php://input',false,null,0,65537);
$answer=\XcVm\Domain\Activation\ActivationMain::serveRelay($_SERVER,$body);
http_response_code($answer['status']);foreach($answer['headers'] as $name=>$value)header($name.': '.$value);echo $answer['body'];
