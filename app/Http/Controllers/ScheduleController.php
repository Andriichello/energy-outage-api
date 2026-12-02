<?php

namespace App\Http\Controllers;

use App\Helpers\ZakarpattiaScheduleFetcher;
use Illuminate\Http\JsonResponse;
use Throwable;

class ScheduleController extends Controller
{
    /**
     * Fetch new schedule images of all energy providers (meant to be called
     * every 30-60 minutes, like `/updated-information/fetch`).
     *
     * @param ZakarpattiaScheduleFetcher $fetcher
     *
     * @return JsonResponse
     * @throws Throwable
     */
    public function fetch(ZakarpattiaScheduleFetcher $fetcher): JsonResponse
    {
        $days = [];

        foreach ($fetcher->sync() as $day => ['status' => $status, 'image' => $image]) {
            $days[$day] = [
                'status' => $status,
                'date' => $image?->date->toDateString(),
                'title_date' => $image?->title_date?->toDateString(),
                'expected_date' => $image?->expected_date->toDateString(),
            ];
        }

        return response()->json([
            'providers' => [
                ZakarpattiaScheduleFetcher::PROVIDER => $days,
            ],
            'success' => true,
            'message' => 'OK',
        ]);
    }
}
