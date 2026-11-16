<?php

namespace App\Services\Canvas;

use App\Traits\AssignmentProperties;
use App\Traits\DateFormatter;

/**
 * Saves assign-tos through the same code the assignment form uses (AssignmentProperties::addAssignTos), so dates
 * pulled from Canvas are stored exactly as if the instructor had typed them in, including who is assigned and the
 * timed-assessment clocks that are carried over.
 */
class AssignToWriter
{
    use AssignmentProperties;
    use DateFormatter;
}
