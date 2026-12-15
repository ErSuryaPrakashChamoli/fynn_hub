<?php

namespace App\Enums;

/**
 * What an API key may do. Abilities follow from the client's kind
 * (ApiClientKind::abilities()).
 */
enum ApiAbility: string
{
    /** Post leads in the website's FynnOn v1 format. */
    case WebsiteLeads = 'website:leads';

    /** Post leads in FynnHub's canonical partner format. */
    case LeadsCreate = 'leads:create';

    /** Read the status of the client's own leads and the changes feed. */
    case LeadsRead = 'leads:read';

    /** Post LMS lifecycle events. */
    case LmsEvents = 'lms:events';

    /** List the leads open for claims in the distribution pools. */
    case PoolRead = 'pool:read';

    /** Claim a pool lead for an employee. */
    case PoolClaim = 'pool:claim';

    /** Deliver Google Ads lead form leads (the key is sent as `google_key`). */
    case GoogleAdsLeads = 'google_ads:leads';
}
