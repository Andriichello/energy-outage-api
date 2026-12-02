<?php

namespace App\Console\Commands;

use App\Helpers\MessageComposer;
use App\Helpers\ZakarpattiaScheduleFetcher;
use Illuminate\Console\Command;

class FetchScheduleForZakarpattia extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:fetch-schedule-for-zakarpattia';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fetch new outage schedule images of Zakarpattia (today and tomorrow), store and parse them';

    /**
     * Execute the console command.
     */
    public function handle(ZakarpattiaScheduleFetcher $fetcher): int
    {
        $failed = false;

        foreach ($fetcher->sync() as $day => ['status' => $status, 'image' => $image, 'error' => $error]) {
            if ($status === ZakarpattiaScheduleFetcher::MISSING) {
                $this->warn("No schedule for $day yet.");

                continue;
            }

            if ($status === ZakarpattiaScheduleFetcher::FAILED) {
                $failed = true;
                $this->error("Schedule for $day failed: $error" . ($image ? " ({$image->source_url})" : ''));

                continue;
            }

            $this->info(sprintf(
                'Schedule for %s (%s): %s, title date %s, expected %s, stored at %s',
                $day,
                $image->date->toDateString(),
                $status,
                $image->title_date?->toDateString() ?? 'unreadable',
                $image->expected_date->toDateString(),
                $image->storage_path
            ));

            $this->table(['Subgroup', 'Off'], array_map(
                fn (string $group, array $slots) => [$group, MessageComposer::intervalsText($slots)],
                array_keys($image->slots),
                $image->slots
            ));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
