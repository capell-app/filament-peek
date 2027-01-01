<?php

declare(strict_types=1);

namespace Capell\FilamentPeek\Exceptions;

use RuntimeException;

/** Its message is written for the person who asked for the preview. */
final class PreviewCannotBePrepared extends RuntimeException {}
