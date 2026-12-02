<?php

namespace Pterodactyl\Exceptions;

class AutoDeploymentException extends DisplayException
{
    public function getStatusCode(): int
    {
        return 409;
    }
}
