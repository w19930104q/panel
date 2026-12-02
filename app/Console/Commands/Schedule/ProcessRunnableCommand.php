<?php

namespace Pterodactyl\Console\Commands\Schedule;

use Illuminate\Console\Command;
use Pterodactyl\Models\Schedule;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\Eloquent\Builder;
use Pterodactyl\Services\Schedules\ProcessScheduleService;

class ProcessRunnableCommand extends Command
{
    protected $signature = 'p:schedule:process';

    protected $description = 'Process schedules in the database and determine which are ready to run.';

    /**
     * Handle command execution.
     */
    public function handle(): int
    {
        // Recover schedules that are stuck in processing state due to a queue
        // service restart or other interruption mid-execution. A schedule is
        // considered stuck when is_processing is true but next_run_at has
        // already passed — meaning the cron window closed without the run
        // completing. The interrupted run is treated as a failure: the
        // schedule will be picked up again naturally on the next cron cycle
        // since next_run_at was already advanced when processing began.
        $stuckSchedules = Schedule::query()
            ->with('tasks')
            ->where('is_processing', true)
            ->whereRaw('next_run_at <= NOW()')
            ->get();

        foreach ($stuckSchedules as $stuck) {
            $this->warn("Schedule #{$stuck->id} ({$stuck->name}) was stuck in processing; interrupted run treated as failure.");

            $stuck->tasks()->update(['is_queued' => false]);
            $stuck->forceFill([
                'is_processing' => false,
            ])->save();
        }

        $schedules = Schedule::query()
            ->with('tasks')
            ->whereRelation('server', fn (Builder $builder) => $builder->whereNull('status'))
            ->where('is_active', true)
            ->where('is_processing', false)
            ->whereRaw('next_run_at <= NOW()')
            ->get();

        if ($schedules->count() < 1) {
            $this->line('There are no scheduled tasks for servers that need to be run.');

            return 0;
        }

        $bar = $this->output->createProgressBar(count($schedules));
        foreach ($schedules as $schedule) {
            $bar->clear();
            $this->processSchedule($schedule);
            $bar->advance();
            $bar->display();
        }

        $this->line('');

        return 0;
    }

    /**
     * Processes a given schedule and logs and errors encountered the console output. This should
     * never throw an exception out, otherwise you'll end up killing the entire run group causing
     * any other schedules to not process correctly.
     *
     * @see https://github.com/pterodactyl/panel/issues/2609
     */
    protected function processSchedule(Schedule $schedule)
    {
        if ($schedule->tasks->isEmpty()) {
            return;
        }

        try {
            $this->getLaravel()->make(ProcessScheduleService::class)->handle($schedule);

            $this->line(trans('command/messages.schedule.output_line', [
                'schedule' => $schedule->name,
                'hash' => $schedule->hashid,
            ]));
        } catch (\Throwable $exception) {
            Log::error($exception, ['schedule_id' => $schedule->id]);

            $this->error("An error was encountered while processing Schedule #$schedule->id: " . $exception->getMessage());
        }
    }
}
