<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** A dispatch rule does not allow this. The message is shown to the person who asked. */
class DispatchRefused extends ConflictHttpException
{
}
