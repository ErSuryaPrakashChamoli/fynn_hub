<?php

use Illuminate\Support\Facades\Schedule;

/*
| FynnHub's scheduled work. In production run `php artisan schedule:work`
| (or cron `* * * * * php artisan schedule:run`) next to Horizon.
*/

Schedule::command('fynnhub:deliveries-relay')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:distribution-expire-pools')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:lms-release-held')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:publish-due')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:campaigns-dispatch')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:workflows-run')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:conversion-results')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:reports-send')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:monitor')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:lms-reconcile')->hourly()->withoutOverlapping(30)->onOneServer();
Schedule::command('fynnhub:reputation-overdue')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:listening-sync')->hourly()->withoutOverlapping(30)->onOneServer();
Schedule::command('fynnhub:meta-check-tokens')->dailyAt('08:00')->timezone('Asia/Kolkata')->onOneServer();
Schedule::command('fynnhub:whatsapp-check')->dailyAt('08:10')->timezone('Asia/Kolkata')->onOneServer();
Schedule::command('fynnhub:google-check')->dailyAt('08:20')->timezone('Asia/Kolkata')->onOneServer();
Schedule::command('fynnhub:ad-platform-check')->dailyAt('08:25')->timezone('Asia/Kolkata')->onOneServer();
Schedule::command('fynnhub:google-imports')->dailyAt('09:15')->timezone('Asia/Kolkata')->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:google-reviews')->hourlyAt(20)->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:meta-comments')->hourlyAt(50)->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:seo-rankings')->hourlyAt(35)->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:meta-sync-forms')->dailyAt('06:30')->timezone('Asia/Kolkata')->onOneServer();
Schedule::command('fynnhub:plan-deliverables')->monthlyOn(1, '06:00')->timezone('Asia/Kolkata')->onOneServer();
Schedule::command('fynnhub:prepare-retainers')->monthlyOn(1, '06:15')->timezone('Asia/Kolkata')->onOneServer();
Schedule::command('fynnhub:invoice-reminders')->dailyAt('10:00')->timezone('Asia/Kolkata')->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:subscription-payments')->everyTenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:subscriptions')->hourlyAt(5)->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:client-renewals')->dailyAt('07:30')->timezone('Asia/Kolkata')->onOneServer();
Schedule::command('fynnhub:asset-rights')->dailyAt('07:45')->timezone('Asia/Kolkata')->onOneServer();
Schedule::command('fynnhub:ads-sync')->dailyAt('06:45')->timezone('Asia/Kolkata')->onOneServer();
Schedule::command('fynnhub:social-sync')->dailyAt('05:30')->timezone('Asia/Kolkata')->onOneServer();
Schedule::command('fynnhub:seo-checks')->dailyAt('03:30')->timezone('Asia/Kolkata')->withoutOverlapping()->onOneServer();
Schedule::command('fynnhub:prune')->dailyAt('02:30')->timezone('Asia/Kolkata')->onOneServer();
Schedule::command('fynnhub:retention')->dailyAt('03:00')->timezone('Asia/Kolkata')->withoutOverlapping()->onOneServer();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
