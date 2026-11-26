<?php

namespace App\Repositories\ReportGeneration;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\Transaction\Transaction;
use Carbon\Carbon;

class GenerateDailyReservationsReportRepository
{
    public function execute(Request $request)
    {
        if (!Auth::user()->hasRole('ADMIN') && !Auth::user()->hasRole('FRONT DESK')) {
            return response()->json(['message' => 'Not authorized']);
        }

        $date = $request->query('date', now()->toDateString());

        $expectedCheckIns = Transaction::with(['guest', 'room'])
            ->whereHas('createdBy', function ($query) {
                if (!auth()->user()->hasRole('ADMIN')) {
                    $query->where('id', auth()->id());
                }
            })
            ->whereDate('check_in_date', $date)
            ->whereNull('deleted_at')
            ->get()
            ->map(function ($transaction) {
                return [
                    'guestName' => optional($transaction->guest)->full_name,
                    'roomNumber' => optional($transaction->room)->room_number,
                    'checkInDate' => $transaction->check_in_date,
                    'checkInTime' => $transaction->check_in_time,
                    'createdBy' => optional($transaction->createdBy)->last_name . ', ' . optional($transaction->createdBy)->first_name,
                ];
            });
        
        $actualCheckIns = Transaction::with(['guest', 'room'])
            ->whereHas('createdBy', function ($query) {
                if (!auth()->user()->hasRole('ADMIN')) {
                    $query->where('id', auth()->id());
                }
            })
            ->whereDate('check_in_date', $date)
            ->where('status', 'CHECKED-IN')
            ->whereNull('deleted_at')
            ->get()
            ->map(function ($transaction) {
                return [
                    'guestName' => optional($transaction->guest)->full_name,
                    'roomNumber' => optional($transaction->room)->room_number,
                    'checkInDate' => $transaction->check_in_date,
                    'checkInTime' => $transaction->transactionHistory->check_in_time,
                    'createdBy' => optional($transaction->createdBy)->last_name . ', ' . optional($transaction->createdBy)->first_name,
                ];
            });

        $expectedCheckOuts = Transaction::with(['guest', 'room'])
            ->whereHas('createdBy', function ($query) {
                if (!auth()->user()->hasRole('ADMIN')) {
                    $query->where('id', auth()->id());
                }
            })
            ->whereDate('check_out_date', $date)
            ->whereNull('deleted_at')
            ->get()
            ->map(function ($transaction) {
                return [
                    'guestName' => optional($transaction->guest)->full_name,
                    'roomNumber' => optional($transaction->room)->room_number,
                    'checkOutDate' => $transaction->check_out_date,
                    'checkOutTime' => $transaction->check_out_time,
                    'createdBy' => optional($transaction->createdBy)->last_name . ', ' . optional($transaction->createdBy)->first_name,
                ];
            });

        $actualCheckOuts = Transaction::with(['guest', 'room'])
            ->whereHas('createdBy', function ($query) {
                if (!auth()->user()->hasRole('ADMIN')) {
                    $query->where('id', auth()->id());
                }
            })
            ->whereDate('check_out_date', $date)
            ->where('status', 'CHECKED-OUT')
            ->whereNull('deleted_at')
            ->get()
            ->map(function ($transaction) {
                return [
                    'guestName' => optional($transaction->guest)->full_name,
                    'roomNumber' => optional($transaction->room)->room_number,
                    'checkOutDate' => $transaction->check_out_date,
                    'checkOutTime' => $transaction->transactionHistory->check_out_time,
                    'createdBy' => optional($transaction->createdBy)->last_name . ', ' . optional($transaction->createdBy)->first_name,
                ];
            });

        $inHouse = Transaction::with(['guest', 'room'])
            ->whereHas('createdBy', function ($query) {
                if (!auth()->user()->hasRole('ADMIN')) {
                    $query->where('id', auth()->id());
                }
            })
            ->whereDate('check_in_date', '<=', $date)
            ->whereDate('check_out_date', '>', $date)
            ->whereNull('deleted_at')
            ->get()
            ->map(function ($transaction) {
                return [
                    'guestName' => optional($transaction->guest)->full_name,
                    'roomNumber' => optional($transaction->room)->room_number,
                    'checkInDate' => $transaction->check_in_date,
                    'checkInTime' => $transaction->check_in_time,
                    'checkOutDate' => $transaction->check_out_date,
                    'checkOutTime' => $transaction->check_out_time,
                    'createdBy' => optional($transaction->createdBy)->last_name . ', ' . optional($transaction->createdBy)->first_name,
                ];
            });

        return response()->json([
            'message' => 'Daily hotel activity summary retrieved successfully.',
            'data' => [
                'date' => $date,
                'expectedCheckIns' => $expectedCheckIns,
                'actualCheckIns' => $actualCheckIns,
                'expectedCheckOuts' => $expectedCheckOuts,
                'actualCheckOuts' => $actualCheckOuts,
                'inHouse' => $inHouse,
            ]
        ]);
    }
}
