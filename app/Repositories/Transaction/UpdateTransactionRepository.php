<?php

namespace App\Repositories\Transaction;

use App\Models\Room\Room;
use Illuminate\Support\Arr;
use App\Models\Amenity\Addon;
use App\Models\Discount\Voucher;
use App\Models\Discount\Discount;
use Illuminate\Support\Facades\DB;
use App\Models\Transaction\Payment;
use Illuminate\Support\Facades\Log;
use App\Models\Amenity\BookingAddon;
use App\Repositories\BaseRepository;
use App\Models\Transaction\Transaction;
use App\Models\Discount\VoucherDiscount;
use App\Models\PaymentType\ChequePayment;
use App\Models\Discount\SeniorPwdDiscount;
use App\Models\PaymentType\CreditCardPayment;
use App\Models\Transaction\TransactionHistory;
use App\Models\CashierSession\CashierSession;
use App\Models\Transaction\VoidRefund;
use App\Models\Transaction\Folio;
use App\Models\Guest\Guest;
use Illuminate\Support\Facades\Validator;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\Mail;
use App\Mail\ReserveConfirmationMail;
use App\Repositories\Transaction\Payment\PaymentAllocator;

class UpdateTransactionRepository extends BaseRepository
{
    protected PaymentAllocator $allocator;

    public function __construct(PaymentAllocator $allocator)
    {
        $this->allocator = $allocator;
    }

    public function execute($request)
    {
        // dd($request);
        // DB::transaction(function() use($request, &$payment, &$transaction) { 
        // try {
            
        // } catch (\Exception $e) {
        //     Log::error("Transaction update error: " . $e->getMessage());
        //     return $this->error("Error: " . $e->getMessage(), 500, [], false);
        // }
        // });

        try {
            DB::beginTransaction();

            $transaction = Transaction::where('reference_number', $request->referenceNumber)
                ->whereNot('payment_status', 'VOIDED')
                ->whereNot('payment_status', 'REFUNDED')
                ->first();

            $user = auth()->user();
            

            // if ($user->hasRole('ADMIN')) {
            //     $cashierSession = CashierSession::where('status', 'ACTIVE')->first();
            // } elseif ($user->hasRole('FRONT DESK')) {
            //     $cashierSession = $user->cashierSessions->where('status', 'ACTIVE')->first();
            // }


            if ($transaction) {
                $transactionHistory = TransactionHistory::where('id', $transaction->transaction_history_id)->first();

                if ($request->paymentType) {
                    if ($user->hasRole('ADMIN')) {

                        $cashierSession = CashierSession::where('user_id', $request->cashierId)->latest()->first();

                        if ($cashierSession->status === 'INACTIVE') {
                            return $this->fail('User\'s cashier is not open');
                        }

                    } elseif ($user->hasRole('FRONT DESK')) {

                        $cashierSession = $user->cashierSessions->where('status', 'ACTIVE')->first();
                        if (!$cashierSession) {
                            return $this->fail('User\'s cashier is not open');
                        }

                    }
                    
                    // validate everything that can fail BEFORE any payment is written
                    $voucher = null;
                    $discountModel = null;
                    if ($request->discount) {
                        $discountName = strtoupper($request->discount);
                        if ($discountName === 'VOUCHER') {
                            $voucher = Voucher::where('code', $request->voucherCode)->firstOrFail();
                            if ($voucher->status !== 'ACTIVE') {
                                return $this->fail('Voucher is not available');
                            }
                        } else {
                            $discountModel = Discount::where('name', $discountName)->first();
                            if (!$discountModel) {
                                return $this->fail("Discount '$discountName' not found.");
                            }
                        }
                    }

                    if ($request->paymentType === 'CREDIT_CARD') {
                        $expiration = Carbon::createFromFormat('m/y', $request->expirationDate)->endOfMonth();
                        if ($expiration->lt(Carbon::now())) {
                            return $this->fail('Credit card is expired');
                        }
                    }

                    $payment = Payment::create([
                        "transaction_id" => $transaction->id,
                        "user_id" => $user->id,
                        "cashier_session_id" => $cashierSession->id,
                        "payment_type" => $request->paymentType ,
                        "amount_received" => $request->amountReceived,
                    ]);

                    // $discount = VoucherDiscount::where('transaction_id', $transaction->id)->first() ?? SeniorPwdDiscount::where('transaction_id', $transaction->id)->first() ?? null;
                    // $discountValue = $discount->value ?? 0;

                    // if ($transaction->payment_status === 'PENDING') {
                    //     $totalReceived = Payment::where('transaction_id', $transaction->id)
                    //         ->sum('amount_received');

                    //     if ($totalReceived >= $transaction->room_total - ($transaction->room_total * $discountValue)) {
                    //         $transaction->update([
                    //             'payment_status' => 'PAID',
                    //         ]);
                    //     } elseif ($payment->amount_received > 0) {
                    //         $transaction->update([
                    //             'payment_status' => 'PARTIAL',
                    //         ]);
                    //     }
                    // } elseif ($transaction->payment_status === 'PARTIAL') {
                    //     $totalReceived = Payment::where('transaction_id', $transaction->id)
                    //         ->sum('amount_received');

                    //     if ($totalReceived >= $transaction->room_total - ($transaction->room_total * $discountValue)) {
                    //         $transaction->update([
                    //             'payment_status' => 'PAID',
                    //         ]);
                    //     }
                    // }

                    $fullAddons = BookingAddon::where('transaction_id', $transaction->id)->get();
                    $lastPurchaseBatch = $fullAddons->max('purchase_batch') ?? 1;

                    $createdAddons = collect();
                    if (isset($request->addons) && isset($transaction->id)) {
                        foreach ($request->addons as $addonData) {
                            $addonModel = Addon::where('name', $addonData['name'])->first();
                            if (!$addonModel) {
                                continue;
                            }

                            $quantity = (int) ($addonData['quantity'] ?? 1);
                            $totalPrice = round($addonModel->price * $quantity, 2);

                            $bookingAddon = BookingAddon::create([
                                "transaction_id" => $transaction->id,
                                "name" => $addonData['name'],
                                "quantity" => $quantity,
                                "total_price" => $totalPrice,
                                "payment_id" => $payment->id,
                                "purchase_batch" => $lastPurchaseBatch + 1
                            ]);

                            $folio = $addonData['folio'] ?? [];

                            $addonFolio = Folio::create([
                                'item' => 'ADDON',
                                'type' => $folio['type'] ?? 'INDIVIDUAL',
                                'transaction_id' => $transaction->id,
                                'booking_addon_id' => $bookingAddon->id,
                                'folio_a_name' => $transaction->guest?->full_name ?? null,
                                'folio_a_charge' => 1 - ($folio['folioB']['charge'] ?? 0) - ($folio['folioC']['charge'] ?? 0) - ($folio['folioD']['charge'] ?? 0),
                                'folio_b_name' => $folio['folioB']['name'] ?? null,
                                'folio_b_charge' => $folio['folioB']['charge'] ?? 0,
                                'folio_b_amount' => $folio['folioB']['amount'] ?? 0,
                                'folio_c_name' => $folio['folioC']['name'] ?? null,
                                'folio_c_charge' => $folio['folioC']['charge'] ?? 0,
                                'folio_c_amount' => $folio['folioC']['amount'] ?? 0,
                                'folio_d_name' => $folio['folioD']['name'] ?? null,
                                'folio_d_charge' => $folio['folioD']['charge'] ?? 0,
                                'folio_d_amount' => $folio['folioD']['amount'] ?? 0,
                            ]);
                            if (($folio['folioB']['amount'] ?? 0 > 0) || ($folio['folioC']['amount'] ?? 0 > 0) || ($folio['folioD']['amount'] ?? 0 > 0)) {
                                $addonFolio->update([
                                    'folio_a_charge' => 0,
                                    'folio_a_amount' => $totalPrice - ($folio['folioB']['amount'] ?? 0) - ($folio['folioC']['amount'] ?? 0) - ($folio['folioD']['amount'] ?? 0),
                                ]);
                            }

                            $createdAddons->push($bookingAddon);
                        }
                    }

                    $fullAddons = BookingAddon::where('transaction_id', $transaction->id)
                        ->whereNot('payment_status', 'VOIDED')
                        ->orderBy('id', 'asc')
                        ->get();

                    // $totalReceived = Payment::where('transaction_id', $transaction->id)
                    //     ->sum('amount_received');
                    // $discountedRoom = $transaction->room_total - ($transaction->room_total * $discountValue);
                    // $addonsPayment = $totalReceived - $discountedRoom;

                    // foreach ($fullAddons as $addon) {
                    //     if (($addonsPayment - $addon->total_price) >= 0) {
                    //         if ($addon->payment_status === 'PENDING' || $addon->payment_status === 'PARTIAL'){
                    //             $addon->update([
                    //                 'payment_status' => 'PAID',
                    //             ]);
                    //         }
                    //         $addonsPayment -= $addon->total_price;
                    //     } elseif ($addonsPayment > 0) {
                    //         if ($addon->payment_status === 'PENDING'){
                    //             $addon->update([
                    //                 'payment_status' => 'PARTIAL',
                    //             ]);
                    //         }
                    //         $addonsPayment = 0;
                    //     }
                    // }


                    // create the discount (validated above)
                    if ($voucher) {
                        VoucherDiscount::create([
                            "payment_id" => $payment->id,
                            "transaction_id" => $transaction->id,
                            "voucher_id" => $voucher->id,
                            "discount" => 'VOUCHER',
                            "value" => $voucher->value,
                        ]);

                        $voucher->update([
                            'usage' => (int)$voucher->usage - 1,
                            'status' => ($voucher->usage - 1 < 1) ? 'INACTIVE' : 'ACTIVE',
                        ]);
                    } elseif ($discountModel) {
                        SeniorPwdDiscount::create([
                            "payment_id" => $payment->id,
                            "transaction_id" => $transaction->id,
                            "discount" => $discountModel->name,
                            "id_number" => $request->idNumber,
                            "value" => $discountModel->value,
                        ]);
                    }

                    // work out which part of the transaction this payment covers
                    $this->allocator->reconcile($transaction);
                    $transaction->refresh();

                    if ($request->paymentType === 'CHEQUE') {

                        ChequePayment::create([
                            "payment_id" => $payment->id,
                            "cheque_number" => $request->chequeNumber,
                            "bank_name" => $request->chequeBankName,
                            "bank_id" => $request->bankId,
                        ]);
                    } elseif ($request->paymentType === 'CREDIT_CARD') {
                        $exp = $request->expirationDate;
                        CreditCardPayment::create([
                            "payment_id" => $payment->id,
                            "card_number" => $request->cardNumber,
                            "card_holder_name" => $request->cardHolderName,
                            "expiration_date" => $exp,
                            "cvc" => $request->cvc,
                            "bank_id" => $request->bankId
                        ]);
                    }

                    if ($transaction->status === "RESERVED") {
                        $transaction->update([
                            "status" => "CONFIRMED",
                            "payment_id" => $payment->id
                        ]);
                        DB::commit();

                        $guest = $transaction->guest;
                        if (app()->environment('production')) {
                            Mail::to($guest->email)->send(new ReserveConfirmationMail($transaction));
                            return $this->success("Reservation Confirmed Successfully.", Arr::collapse([
                                $this->getCamelCase($guest->toArray()),
                                $this->getCamelCase($transaction->toArray()),
                                $this->getCamelCase($payment->toArray())
                            ]));
                        }
                    }

                    $transaction->room->update([
                        "status" => strtoupper("OCCUPIED")
                    ]);
                    DB::commit();
                } elseif (!isset($request->status)) {
                    if ($transaction->payment_status !== 'VOIDED' && $transaction->payment_status !== 'REFUNDED') {
                        if (isset($request->checkInOut)) {
                            if ($transactionHistory) {
                                if ($request->checkInDate && $request->checkInTime) {
                                    $transactionHistory->update([
                                        "check_in_date" => $request->checkInDate ?? null,
                                        "check_in_time" => $request->checkInTime ?? null,
                                    ]);
                                    $transaction->update([
                                        "check_in_date" => $request->checkInDate ?? null,
                                        "check_in_time" => $request->checkInTime ?? null,
                                    ]);
                                }

                                if ($request->checkOutDate && $request->checkOutTime) {
                                    // settle any leftover credit, then make sure nothing is owed
                                    $this->allocator->reconcile($transaction);
                                    if ($this->allocator->outstanding($transaction) > 0) {
                                        return $this->fail('Transaction not fully paid');
                                    }
                                    $transaction->refresh();

                                    $transactionHistory->update([
                                        "check_out_date" => $request->checkOutDate ?? null,
                                        "check_out_time" => $request->checkOutTime ?? null,
                                    ]);
                                    $transaction->update([
                                        "check_out_date" => $request->checkOutDate ?? null,
                                        "check_out_time" => $request->checkOutTime ?? null,
                                    ]);
                                }

                            } else {
                                $transactionHistory = TransactionHistory::create([
                                    "check_in_date" => $request->checkInDate ?? null,
                                    "check_in_time" => $request->checkInTime ?? null,
                                    "check_out_date" => $request->checkOutDate ?? null,
                                    "check_out_time" => $request->checkOutTime ?? null
                                ]);

                                $transaction->update([
                                    "transaction_history_id" => $transactionHistory->id
                                ]);
                            }
                            $response = $this->updateTransactionAndRoomStatus($transaction, $request);
                            if ($response) {
                                return $this->finish($response);
                            }
                        } else {
                            $transaction->update([
                                "check_in_date" => $request->checkInDate ?? $transaction->check_in_date,
                                "check_in_time" => $request->checkInTime ?? $transaction->check_in_time,
                                "check_out_date" => $request->checkOutDate ?? $transaction->check_out_date,
                                "check_out_time" => $request->checkOutTime ?? $transaction->check_out_time
                            ]);
                            // $checkIn = Carbon::parse($request->check_in_date ?? $transaction->check_in_date);
                            // $checkOut = Carbon::parse($request->check_out_date ?? $transaction->check_out_date);

                            // $period = CarbonPeriod::create($checkIn, $checkOut->subDay()); 

                            // $roomTypeRates = $transaction->room->roomType->rates;

                            // $total = 0;
                            // foreach ($period as $date) {
                            //     $day = strtolower($date->format('l'));
                            //     $rate = $roomTypeRates
                            //         ->first(function ($r) use ($date) {
                            //             return (!$r->start_date || $date->gte(Carbon::parse($r->start_date)))
                            //                 && (!$r->end_date || $date->lte(Carbon::parse($r->end_date)));
                            //         });
                            //     $extraPersonCharge = (float)$transaction->number_of_guest * ((float)$rate->{$day} / (float)$transaction->room->roomType->capacity / 2); 
                            //     $dailyTotal = $extraPersonCharge + $rate->{$day};

                            //     if ($rate) {
                            //         $total += $dailyTotal;
                            //     }
                            // }

                            // $transaction->update([
                            //     'room_total' =>  $total
                            // ]);
                        }

                        $guestDetails = null;

                        $guestDetails = [
                            'reference_number' => $this->guestReferenceNumber(),
                            'first_name' => strtoupper($request->guest['firstName'] ?? $transaction->guest->first_name),
                            'middle_name' => strtoupper($request->guest['middleName'] ?? $transaction->guest->middle_name),
                            'last_name' => strtoupper($request->guest['lastName'] ?? $transaction->guest->last_name),
                            'province' => strtoupper($request->guest['address']['province'] ?? $transaction->guest->province),
                            'city' => strtoupper($request->guest['address']['city'] ?? $transaction->guest->city),
                            'phone_number' => $request->guest['contact']['phoneNum'] ?? $transaction->guest->phone_number,
                            'email' => $request->guest['contact']['email'] ?? $transaction->guest->email,
                            'id_type' => strtoupper($request->guest['id']['type'] ?? $transaction->guest->id_type),
                            'id_number' => $request->guest['id']['number'] ?? $transaction->guest->id_number,
                        ];

                        if ($guestDetails) {
                            $transaction->guest->update($guestDetails);

                            $transaction->update([
                                'number_of_guest' => $request->guest['extraPerson'] ?? $transaction->number_of_guest,
                            ]);
                        }

                        if (isset($request->paymentStatus)) {
                            // if (!$user->hasRole('ADMIN')) {
                            //     return $this->fail('Only admin can void or refund a transaction');
                            // }

                            $response = $this->voidRefundTransaction($transaction, $request);
                            if ($response === null) {
                                return $this->fail('Cannot void or refund room');
                            }
                            if ($response->getStatusCode() < 400) {
                                $transaction->room->update([
                                    'status' => 'UNCLEAN',
                                ]);
                            }
                            return $this->finish($response);
                        }

                        if (isset($request->addonsPaymentStatus)) {
                            // if (!$user->hasRole('ADMIN')) {
                            //     return $this->fail('Only admin can void or refund an item');
                            // }

                            $response = $this->voidRefundAddons($transaction, $request);
                            if (!$response) {
                                return $this->fail('Cannot void or refund item');
                            }
                            return $this->finish($response);
                        }

                    } else {
                        return $this->fail('Transaction already voided or refunded');
                    }

                } else {
                    return $this->fail('Invalid status provided.');
                }
            } else {
                return $this->fail('Transaction not found.');
            }

            DB::commit();
            // show payment and transaction if successul payment
            //     $data = [
            //         'payment' => $payment,
            //         'transaction' => $transaction
            //     ];
            //     return $this->success("Transaction updated successfully.", $data);
            // }
            // return $this->success("Transaction updated successfully.");
    
            return $this->success("Transaction updated successfully.", [
                'payment' => $payment ?? null,
                'transaction' => $transaction ?? null,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("Transaction update error: " . $e->getMessage());
            return $this->error("Error: " . $e->getMessage(), 500, [], false);
        }
    }

    private function updateTransactionAndRoomStatus($transaction, $request)
    {
        if ($request->checkInDate && $request->checkInTime) {
            $transaction->update(["status" => "CHECKED-IN"]);

            $room = $transaction->room;
            $room->update(["status" => "OCCUPIED"]);

            return $this->success('Check-in successful');
        } elseif ($request->checkOutDate && $request->checkOutTime) {
            $fullAddons = BookingAddon::where('transaction_id', $transaction->id)
                ->whereNot('payment_status', 'VOIDED')
                ->whereNot('payment_status', 'REFUNDED')
                ->get();
            if ($transaction->payment_status === 'PAID') {
                foreach ($fullAddons as $addon) {
                    if ($addon->payment_status === 'PENDING' || $addon->payment_status === 'PARTIAL') {
                        return $this->error('Transaction not fully paid');
                    }
                }
                $transaction->update(["status" => "CHECKED-OUT"]);

                $room = $transaction->room;
                $room->update(["status" => "UNCLEAN"]);

                return $this->success('Check-out successful');
            } else {
                return $this->error('Transaction not fully paid');
            }
        }
    }

    private function fail($message)
    {
        DB::rollBack();

        return $this->error($message);
    }

    /** Commit on success, roll back when the helper produced an error response. */
    private function finish($response)
    {
        if ($response->getStatusCode() >= 400) {
            DB::rollBack();
        } else {
            DB::commit();
        }

        return $response;
    }

    private function voidRefundTransaction($transaction, $request)
    {
        // make sure statuses reflect what was actually paid before deciding
        $this->allocator->reconcile($transaction);
        $transaction->refresh();

        $fullAddons = BookingAddon::where('transaction_id', $transaction->id)
            ->get();

        $discount = VoucherDiscount::where('transaction_id', $transaction->id)->first() ?? SeniorPwdDiscount::where('transaction_id', $transaction->id)->first() ?? null;
        $discountValue = $discount->value ?? 0;

        $cashierSession = CashierSession::where('user_id', $request->cashierId)
            ->where('status', 'ACTIVE')
            ->latest()
            ->first();

        if (!$cashierSession) {
            return $this->error('Cashier is inactive');
        }

        if ($request->paymentStatus === 'VOIDED') {
            // nothing has been paid yet, so there is nothing to give back
            if ($transaction->payment_status !== 'PENDING') {
                return null;
            }

            foreach ($fullAddons as $addon) {
                if ($addon->payment_status !== 'VOIDED') {
                    $addon->update([
                        'payment_status' => 'VOIDED',
                    ]);
                }
                VoidRefund::create([
                    'type' => 'VOID',
                    'item' => 'ADDON',
                    'transaction_id' => $transaction->id,
                    'cashier_session_id' => $cashierSession->id,
                    'amount' => number_format((float) $addon->total_price, 2, '.', ''),
                ]);
            }

            $transaction->update([
                'payment_status' => 'VOIDED',
            ]);

            $voided = VoidRefund::create([
                'type' => 'VOID',
                'item' => 'ROOM',
                'transaction_id' => $transaction->id,
                'cashier_session_id' => $cashierSession->id,
                'amount' => number_format((float) (($transaction->room_total - ($transaction->room_total * $discountValue)) + $fullAddons->sum('total_price')), 2, '.', ''),
            ]);
            return $this->success('Transaction voided successfully', $voided);

        } elseif ($request->paymentStatus === 'REFUNDED') {
            // money has been received (fully or partially) for the room
            if (!in_array($transaction->payment_status, ['PAID', 'PARTIAL'])) {
                return null;
            }

            foreach ($fullAddons as $addon) {
                if (in_array($addon->payment_status, ['REFUNDED', 'VOIDED'])) {
                    continue;
                }

                $addonPaid = $this->allocator->allocated($transaction, $addon);

                if ($addonPaid > 0) {
                    // refund what was actually paid for this addon
                    $this->allocator->reverse($transaction, $addon, 'REFUND');
                    $addon->update([
                        'payment_status' => 'REFUNDED',
                    ]);

                    VoidRefund::create([
                        'type' => 'REFUND',
                        'item' => 'ADDON',
                        'transaction_id' => $transaction->id,
                        'addon_id' => $addon->id,
                        'cashier_session_id' => $cashierSession->id,
                        'amount' => number_format($addonPaid, 2, '.', ''),
                    ]);
                } else {
                    $addon->update([
                        'payment_status' => 'VOIDED',
                    ]);

                    VoidRefund::create([
                        'type' => 'VOID',
                        'item' => 'ADDON',
                        'transaction_id' => $transaction->id,
                        'addon_id' => $addon->id,
                        'cashier_session_id' => $cashierSession->id,
                        'amount' => number_format((float) $addon->total_price, 2, '.', ''),
                    ]);
                }
            }

            $roomPaid = $this->allocator->reverse($transaction, null, 'REFUND');

            $transaction->update([
                'payment_status' => 'REFUNDED',
            ]);

            $refunded = VoidRefund::create([
                'type' => 'REFUND',
                'item' => 'ROOM',
                'transaction_id' => $transaction->id,
                'cashier_session_id' => $cashierSession->id,
                'amount' => number_format($roomPaid, 2, '.', ''),
            ]);
            return $this->success('Transaction refunded successfully', $refunded);
        }

        return null;
    }

    private function voidRefundAddons($transaction, $request)
    {
        $addon = BookingAddon::where('id', $request->addonId)
            ->where('transaction_id', $transaction->id)
            ->first();

        $cashierSession = CashierSession::where('user_id', $request->cashierId)
            ->where('status', 'ACTIVE')
            ->latest()
            ->first();

        if (!$cashierSession) {
            return $this->error('Cashier is inactive');
        }

        if (!$addon) {
            return $this->error('Addon not found');
        }

        // make sure the addon status reflects what was actually paid
        $this->allocator->reconcile($transaction);
        $addon->refresh();

        if ($request->addonsPaymentStatus === 'VOIDED') {
            // only an addon with nothing paid towards it can be voided
            if ($addon->payment_status !== 'PENDING') {
                return null;
            }

            $addon->update([
                'payment_status' => 'VOIDED',
            ]);

            $voided = VoidRefund::create([
                'type' => 'VOID',
                'item' => 'ADDON',
                'transaction_id' => $transaction->id,
                'addon_id' => $addon->id,
                'cashier_session_id' => $cashierSession->id,
                'amount' => number_format((float) $addon->total_price, 2, '.', ''),
            ]);
            return $this->success('Addon voided successfully', $voided);

        } elseif ($request->addonsPaymentStatus === 'REFUNDED') {
            // fully or partially paid addons are refunded for what was actually paid
            if (!in_array($addon->payment_status, ['PAID', 'PARTIAL'])) {
                return null;
            }

            $addonAmount = $this->allocator->reverse($transaction, $addon, 'REFUND');
            $addon->update([
                'payment_status' => 'REFUNDED',
            ]);

            $refunded = VoidRefund::create([
                'type' => 'REFUND',
                'item' => 'ADDON',
                'transaction_id' => $transaction->id,
                'addon_id' => $addon->id,
                'cashier_session_id' => $cashierSession->id,
                'amount' => number_format($addonAmount, 2, '.', ''),
            ]);
            return $this->success('Addon refunded successfully', $refunded);
        }

        return null;
    }
}
