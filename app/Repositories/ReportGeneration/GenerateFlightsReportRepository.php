<?php

namespace App\Repositories\ReportGeneration;

use App\Repositories\BaseRepository;
use App\Models\Transaction\Flight;
use Carbon\Carbon;

class GenerateFlightsReportRepository extends BaseRepository
{
    public function execute($request){
        $date = $request->query('date', now()->toDateString());
        $user = auth()->user();

        $expectedFlightArrivals = Flight::whereDate('arrival_date', $date)
            ->whereHas('createdBy', function ($query) use ($user) {
                if (!$user->hasRole('ADMIN')) {
                    $query->where('id', auth()->id());
                }
            })
            ->get()
            ->map(function ($flight) {
                return [
                    'transaction' => $flight->transaction->reference_number,
                    'flightNumber' => $flight->flight_number,
                    'roomNumber' => $flight->transaction->room->room_number,
                    'guestName' => $flight->full_name,
                    'arrivalDate' => $flight->arrival_date,
                    'arrivalTime' => $flight->arrival_time,
                ];
            });
        
        $expectedFlightDepartures = Flight::whereDate('departure_date', $date)
            ->whereHas('createdBy', function ($query) use ($user) {
                if (!$user->hasRole('ADMIN')) {
                    $query->where('id', auth()->id());
                }
            })
            ->get()
            ->map(function ($flight) {
                return [
                    'transaction' => $flight->transaction->reference_number,
                    'flightNumber' => $flight->flight_number,
                    'roomNumber' => $flight->transaction->room->room_number,
                    'guestName' => $flight->full_name,
                    'departureDate' => $flight->departure_date,
                    'departureTime' => $flight->departure_time,
                ];
            });

        
        
        return response()->json([
            'Expected flight arrivals for: ' . $date => $expectedFlightArrivals,
            'Expected flight departures for: ' . $date => $expectedFlightDepartures,
        ]);
    }
}
