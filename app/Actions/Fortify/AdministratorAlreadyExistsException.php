<?php

namespace App\Actions\Fortify;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Thrown when an account is created although the installation already has its administrator.
 *
 * It is a "not found" error, so that a request that gets this far is answered like one that the closed registration
 * routes turned away, with a 404 that does not say why.
 */
class AdministratorAlreadyExistsException extends NotFoundHttpException
{
    /**
     * What is said to someone at the command line, who is told why.
     */
    public const MESSAGE = 'An administrator already exists, so no further account can be created.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
