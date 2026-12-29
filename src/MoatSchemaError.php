<?php

declare(strict_types=1);

namespace K9o;

/** Thrown by the `Moat` constructor when its options or a schema are not valid, such as a schema keyword Moat does not support. */
final class MoatSchemaError extends \InvalidArgumentException {}
