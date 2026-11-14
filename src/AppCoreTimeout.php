<?php

declare(strict_types=1);

namespace K9o;

/** Thrown by an `AppCore` when the token exchange ran past the `timeout_ms` it was given. */
final class AppCoreTimeout extends \RuntimeException
{
}
