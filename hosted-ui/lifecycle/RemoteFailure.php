<?php
declare(strict_types=1);
namespace Horus\Lifecycle;

final class RemoteFailure extends \RuntimeException {
    public function __construct(string $code,public readonly bool $restored,public readonly bool $attention=false){parent::__construct($code);}
}
