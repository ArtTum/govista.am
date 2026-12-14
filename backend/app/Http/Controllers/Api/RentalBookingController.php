<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RentalBooking;
use Illuminate\Http\Request;

class RentalBookingController extends Controller
{
    public function options(Request $request, string $slug, RentalBooking $booking)
    {
        $input = $request->validate(['locale' => ['required', 'in:hy,ru,en'], 'pickup_location' => ['nullable', 'integer', 'min:1'], 'dropoff_location' => ['nullable', 'integer', 'min:1']]);
        return response()->json($booking->options($booking->service($slug), $input['locale'], $input))
            ->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
    }

    public function quote(Request $request, string $slug, RentalBooking $booking)
    {
        $input = $request->validate([
            'locale' => ['required', 'in:hy,ru,en'],
            'pickup_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:'.now()->addYear()->toDateString()],
            'pickup_time' => ['required', 'date_format:H:i'],
            'return_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:pickup_date', 'before_or_equal:'.now()->addYear()->toDateString()],
            'return_time' => ['nullable', 'date_format:H:i'],
            'pickup_location' => ['nullable', 'integer', 'min:1'], 'dropoff_location' => ['nullable', 'integer', 'min:1'],
            'round_trip' => ['required', 'boolean'], 'reverse' => ['required', 'boolean'],
            'passengers' => ['required', 'integer', 'min:1', 'max:100'], 'bags' => ['required', 'integer', 'min:0', 'max:100'],
            'class_key' => ['nullable', 'string', 'max:50'],
            'additionals' => ['present', 'array', 'max:15'], 'additionals.*' => ['array:id,quantity'],
            'additionals.*.id' => ['required', 'integer', 'distinct', 'min:1'], 'additionals.*.quantity' => ['required', 'integer', 'min:1', 'max:10'],
        ]);
        return response()->json($booking->quote($booking->service($slug), $input['locale'], $input))
            ->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
    }
}
