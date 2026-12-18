<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A read-only directory of LMS employees seen in assignment events, with
 * the team the LMS last listed them in. FynnHub never assigns leads; it
 * only shows who the LMS assigned.
 */
#[Fillable(['lms_employee_id', 'name', 'designation', 'team', 'last_seen_at'])]
class LmsEmployee extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
        ];
    }
}
