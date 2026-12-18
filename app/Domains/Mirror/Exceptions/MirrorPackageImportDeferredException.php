<?php

namespace App\Domains\Mirror\Exceptions;

use Exception;

/**
 * A package has too many versions to import within a web request, so it is
 * imported by a queued job instead.
 */
class MirrorPackageImportDeferredException extends Exception
{
    //
}
