<?php

namespace App\Events;

use App\Models\CourseEnrollment;
use Illuminate\Foundation\Events\Dispatchable;

class CourseEnrollmentSubmitted
{
    use Dispatchable;

    public function __construct(public readonly CourseEnrollment $enrollment)
    {
    }
}
