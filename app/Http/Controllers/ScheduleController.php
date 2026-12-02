<?php

namespace App\Http\Controllers;

use App\Helpers\ZakarpattiaScheduleFetcher;
use Illuminate\Http\JsonResponse;

class ScheduleController extends Controller
{
    /**
     * Fetch new schedule images of all energy providers (meant to be called
     * every 30-60 minutes by Cloud Scheduler, like `/updated-information/fetch`).
     *
     * Failures are reported to Bugsnag and the admins by the fetcher, and
     * listed in the response.
     *
     * @param ZakarpattiaScheduleFetcher $fetcher
     *
     * @return JsonResponse
     */
    public function fetch(ZakarpattiaScheduleFetcher $fetcher): JsonResponse
    {
        $days = [];

        foreach ($fetcher->sync() as $day => ['status' => $status, 'image' => $image, 'error' => $error]) {
            $days[$day] = [
                'status' => $status,
                'date' => $image?->date->toDateString(),
                'title_date' => $image?->title_date?->toDateString(),
                'expected_date' => $image?->expected_date->toDateString(),
                'error' => $error,
            ];
        }

        $success = !in_array(ZakarpattiaScheduleFetcher::FAILED, array_column($days, 'status'));

        return response()->json([
            'providers' => [
                ZakarpattiaScheduleFetcher::PROVIDER => $days,
            ],
            'success' => $success,
            'message' => $success ? 'OK' : 'Some schedules failed',
        ]);
    }
}
