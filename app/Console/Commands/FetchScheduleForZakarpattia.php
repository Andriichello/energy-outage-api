<?php

namespace App\Console\Commands;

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
        foreach ($fetcher->sync() as $day => ['status' => $status, 'image' => $image]) {
            if ($image === null) {
                $this->warn("No schedule for $day yet.");

                continue;
            }

            $title = $image->title_date?->toDateString() ?? 'unreadable';

            $this->info(sprintf(
                'Schedule for %s (%s): %s, title date %s, expected %s, stored at %s',
                $day,
                $image->date->toDateString(),
                $status,
                $title,
                $image->expected_date->toDateString(),
                $image->storage_path
            ));

            $this->table(['Subgroup', 'Off'], array_map(
                fn (string $group, array $intervals) => [
                    $group,
                    implode(', ', array_map(fn (array $i) => "{$i['from']}–{$i['to']}", $intervals)) ?: '—',
                ],
                array_keys($image->intervals),
                $image->intervals
            ));
        }

        return self::SUCCESS;
    }
}
