<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Exception;

/** @internal The provider returned an older version than the retained observation. */
final class StaleObservationException extends EvidenceException {}
