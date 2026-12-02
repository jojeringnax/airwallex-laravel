<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Exception;

/** A canonical read raced with a newer observation. Refresh before proceeding. */
final class ConcurrentObservationException extends ConflictException {}
