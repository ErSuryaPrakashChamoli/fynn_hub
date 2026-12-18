<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A read-only directory of LMS employees seen in assignment events, with
 * the team the LMS last listed them in. FynnHub never assigns leads; it
 * only shows who the LMS assigned. Each LMS numbers its own employees, so
 * one is known by its LMS (`lms_scope`: 0 the organization's, otherwise the
 * client whose own LMS it is) and the id there.
 */
#[Fillable(['lms_scope', 'lms_employee_id', 'name', 'designation', 'team', 'last_seen_at'])]
class LmsEmployee extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'lms_scope' => 'integer',
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * One key for an employee across LMSs.
     */
    public static function key(int $lmsScope, string $lmsEmployeeId): string
    {
        return $lmsScope.':'.$lmsEmployeeId;
    }

    /**
     * The names known for employees given as keys, by key, and those of
     * employees with the same id in another LMS.
     *
     * @param  iterable<int, string>  $keys
     * @return array<string, string>
     */
    public static function namesByKey(iterable $keys): array
    {
        return self::query()
            ->whereIn('lms_employee_id', collect($keys)->map(fn (string $key): string => Str::after($key, ':'))->unique()->values()->all())
            ->get(['lms_scope', 'lms_employee_id', 'name'])
            ->mapWithKeys(fn (self $employee): array => [self::key($employee->lms_scope, $employee->lms_employee_id) => $employee->name])
            ->all();
    }
}
