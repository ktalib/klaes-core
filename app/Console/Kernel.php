<?php

namespace App\Console;

use App\Console\Commands\CleanupExpiredDigitalAccess;
use App\Console\Commands\CleanupStaleDrafts;
use App\Console\Commands\RebuildPropIds;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        CleanupStaleDrafts::class,
        \App\Console\Commands\CleanupShelfLocationAndBatchUpdate::class,
        \App\Console\Commands\AssignGroupingMetadataCommand::class,
        RebuildPropIds::class,
        \App\Console\Commands\SyncPayrollRatesCommand::class,
        \App\Console\Commands\ProcessDailyAttendance::class,
        \App\Console\Commands\ProcessAutoLogout::class,
        \App\Console\Commands\VerifyCommissioningMirror::class,
        \App\Console\Commands\BackfillPropIdMaster::class,
        CleanupExpiredDigitalAccess::class,
        \App\Console\Commands\SpaTriggerSecondService::class,
        \App\Console\Commands\SpaSmsDoctor::class,
        \App\Console\Commands\PhsLowBalanceReminders::class,
        \App\Console\Commands\ExpireCaveats::class,
        \App\Console\Commands\KlaesSmsDoctor::class,
        \App\Console\Commands\PhoneVerificationStatus::class,
        \App\Console\Commands\CadastralTimelineEvaluate::class,
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('drafts:cleanup')->dailyAt('02:00')->withoutOverlapping();
        $schedule->command('attendance:process --queue')->dailyAt('05:30')->withoutOverlapping();
        $schedule->command('activity:auto-logout')->everyTenMinutes()->withoutOverlapping();

        // Release expired file number reservations regularly
        $schedule->call(function () {
            $service = app(\App\Services\FileNumberReservationService::class);
            $released = $service->releaseExpiredReservations();

            if ($released > 0) {
                \Log::info("Released {$released} expired file number reservations");
            }
        })->everyFiveMinutes()->name('cleanup-file-reservations');

        // Keep PropID_Master synced with legacy tables to prevent collisions
        $schedule->command('propid:backfill')->dailyAt('01:00')->withoutOverlapping();

        // Audit file_indexings.prop_id against PropID_Master. Read-only by design: raw-SQL
        // and bulk-import writes bypass the controller's validation, so this drift report is
        // the only thing that catches them. Review the CSV, then repair with --apply.
        $schedule->command('propid:reconcile-indexing')->dailyAt('01:30')->withoutOverlapping();
        $schedule->command('op:serial-integrity')->dailyAt('03:15')->withoutOverlapping();

        // LAAS Portal: correct retired/restored badges and queue registered
        // transfers for staff. The hooks do this live; this is the safety net.
        $schedule->command('laas:reconcile')->dailyAt('03:30')->withoutOverlapping();

        // Blind scan: record folders copied onto F: outside the page (Explorer
        // bulk copies). Page uploads record themselves; this only fills gaps.
        $schedule->command('blind-scan:register --registry=all --since=' . now()->subDays(3)->toDateString())
            ->dailyAt('00:30')->withoutOverlapping();

        // Clean up expired Digital File Request temp copies daily at 03:00
        $schedule->command('dfr:cleanup-expired')->dailyAt('03:00')->withoutOverlapping();

        // Auto-trigger second serve notices for SPAS first-serve records 14+ days old
        $schedule->command('spa:trigger-second-service')->dailyAt('08:00')->withoutOverlapping();

        // Evaluate Cadastral processing timers every 15 minutes so reminders,
        // warnings and penalties stay current without needing live polling.
        // 2026-11-09: the first version looped forever (run of 2026-11-08 21:30 held up every scheduled job
        // until stopped) and its columns were never created. Fixed: migration 2026_11_09_020000, whole-second
        // arithmetic with a loop guard. The 10-minute expiry frees the overlap lock if a run ever dies.
        $schedule->command('cadastral:timeline-evaluate')->everyFifteenMinutes()->withoutOverlapping(10)->runInBackground();

        // Warn PHS organizations whose token balance is running low (daily).
        $schedule->command('phs:low-balance-reminders')->dailyAt('07:00')->withoutOverlapping();

        // REV-M recurring bills: next-payment-due SMS, and the next cycle's bill on the due date.
        $schedule->command('bills:cycle')->dailyAt('07:30')->withoutOverlapping();

        // Survey public beacon pool (CR 03112026): fills the next prefix only when the free numbers run low.
        $schedule->command('survey:beacon-pool --apply')->dailyAt('04:15')->withoutOverlapping();

        // OPs grouped by layout (CR 03112026 item 2): new spellings of a TP number join their group. Writes no Deeds row.
        $schedule->command('survey:sync-op-tp-groups --apply')->dailyAt('04:30')->withoutOverlapping();

        // e-Charting plots' Original / Current Allottee follow their MLS file (Change Request 02122026 item 3).
        $schedule->command('echarting:refresh-allottees')->dailyAt('04:45')->withoutOverlapping();

        /*
         | Lift caveats that have run their six months.
         |
         | DELIBERATELY LEFT COMMENTED OUT. Nothing in this system has ever moved
         | a caveat off 'active', so the first run will find a backlog going back
         | years and will clear the is_caveated flags that block dealings on
         | those properties -- which is not something to discover by scheduling
         | it. Run `php artisan caveats:expire --dry-run`, read the list, and
         | uncomment this only once the Ministry has agreed to it.
         */
        // $schedule->command('caveats:expire')->dailyAt('02:30')->withoutOverlapping();
     }



    //  protected function  op(Schedule $schedule)
    //  // op tenmpfileno and prop_id  check and clear 
     
    //  {
    //       $schedule->call;
    //       $opService = app(\App\Services\OpCleanupService::class);$opService->cleanupOpTempFilenoAndPropId();
    //       $

    //  }
     
 



    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
