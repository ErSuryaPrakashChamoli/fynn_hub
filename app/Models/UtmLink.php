<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A campaign link built with the UTM builder, kept so the team reuses the
 * same names. `url` is the base URL with the UTM parameters added.
 */
#[Fillable(['organization_id', 'workspace_id', 'name', 'base_url', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'url', 'created_by_user_id'])]
class UtmLink extends Model
{
    use BelongsToOrganization, BelongsToWorkspace;

    /**
     * Add UTM parameters to a URL, replacing any it already has and keeping
     * its other parameters and fragment.
     *
     * @param  array{utm_source: string, utm_medium: string, utm_campaign: string, utm_content?: ?string, utm_term?: ?string}  $parameters
     */
    public static function build(string $baseUrl, array $parameters): string
    {
        $fragment = '';

        if (($hash = strpos($baseUrl, '#')) !== false) {
            $fragment = substr($baseUrl, $hash);
            $baseUrl = substr($baseUrl, 0, $hash);
        }

        [$path, $query] = array_pad(explode('?', $baseUrl, 2), 2, '');
        $kept = array_values(array_filter(explode('&', $query), fn (string $pair): bool => $pair !== '' && ! preg_match('/^utm_(source|medium|campaign|content|term)=/i', $pair)));
        $utm = array_filter(
            array_map(fn (?string $value): string => trim((string) $value), $parameters),
            fn (string $value): bool => $value !== '',
        );

        $query = implode('&', [...$kept, ...array_map(fn (string $key, string $value): string => $key.'='.rawurlencode($value), array_keys($utm), $utm)]);

        return $path.($query === '' ? '' : '?'.$query).$fragment;
    }
}
