<?php

namespace App\Services;

use App\Mail\ClientEmailVerificationCode;
use App\Models\Client;
use App\Models\ClientEmailVerification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Confirms that a client's e-mail exists and is theirs: a 6-digit code is mailed
 * to it and the operator types it in while the client is at the desk. Money is
 * not disbursed while a filled-in e-mail is unverified (see Client::emailBlocksDisbursement()).
 */
class ClientEmailVerificationService
{
    public const CODE_TTL_MINUTES = 10;
    public const RESEND_AFTER_SECONDS = 60;
    public const MAX_ATTEMPTS = 5;

    /**
     * Mails a new code to the client's current e-mail. Any earlier code stops working.
     *
     * @return array{ok: bool, status: int, error_code?: string, message: string, retry_after?: int, expires_at?: string}
     */
    public function send(Client $client, ?int $userId = null): array
    {
        $email = trim((string) $client->email);
        if ($email === '') {
            return $this->fail(422, 'EMAIL_MISSING', 'Հաճախորդի էլ. փոստը լրացված չէ։');
        }
        if ($client->email_verified_at) {
            return $this->fail(409, 'EMAIL_ALREADY_VERIFIED', 'Էլ. փոստն արդեն հաստատված է։');
        }

        $last = ClientEmailVerification::where('client_id', $client->id)->latest('id')->first();
        if ($last && $last->created_at && $last->created_at->gt(now()->subSeconds(self::RESEND_AFTER_SECONDS))) {
            $wait = self::RESEND_AFTER_SECONDS - $last->created_at->diffInSeconds(now());
            return $this->fail(429, 'CODE_RECENTLY_SENT', "Նոր կոդ կարելի է ուղարկել {$wait} վայրկյանից։", ['retry_after' => max(1, $wait)]);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = Carbon::now()->addMinutes(self::CODE_TTL_MINUTES);

        try {
            DB::transaction(function () use ($client, $email, $code, $expiresAt, $userId) {
                // Only the newest code counts.
                ClientEmailVerification::where('client_id', $client->id)
                    ->whereNull('verified_at')
                    ->where('expires_at', '>', now())
                    ->update(['expires_at' => now()]);

                ClientEmailVerification::create([
                    'client_id'  => $client->id,
                    'email'      => $email,
                    'code_hash'  => Hash::make($code),
                    'expires_at' => $expiresAt,
                    'sent_by'    => $userId,
                ]);

                // Inside the transaction: a code that could not be mailed is not kept.
                Mail::to($email)->send(new ClientEmailVerificationCode($code, self::CODE_TTL_MINUTES));
            });
        } catch (\Throwable $e) {
            Log::error('Client e-mail verification code could not be sent', [
                'client_id' => $client->id,
                'error'     => $e->getMessage(),
            ]);
            return $this->fail(502, 'EMAIL_SEND_FAILED', 'Չհաջողվեց ուղարկել նամակը։ Ստուգեք հասցեն կամ փորձեք ավելի ուշ։');
        }

        return [
            'ok'         => true,
            'status'     => 200,
            'message'    => 'Հաստատման կոդն ուղարկված է ' . $email . ' հասցեին։',
            'expires_at' => $expiresAt->toDateTimeString(),
        ];
    }

    /**
     * Checks the code the operator typed in and, if it matches, marks the e-mail verified.
     *
     * @return array{ok: bool, status: int, error_code?: string, message: string, attempts_left?: int, email_verified_at?: string}
     */
    public function verify(Client $client, string $code): array
    {
        return DB::transaction(function () use ($client, $code) {
            $client = Client::whereKey($client->id)->lockForUpdate()->firstOrFail();

            if ($client->email_verified_at) {
                return $this->fail(409, 'EMAIL_ALREADY_VERIFIED', 'Էլ. փոստն արդեն հաստատված է։');
            }

            $email = trim((string) $client->email);
            $row = ClientEmailVerification::where('client_id', $client->id)
                ->whereNull('verified_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            // A code sent to an address the client no longer has does not verify the new one.
            if (!$row || $email === '' || strcasecmp($row->email, $email) !== 0 || $row->expires_at->lte(now())) {
                return $this->fail(422, 'CODE_EXPIRED', 'Կոդը չկա կամ ժամկետանց է։ Ուղարկեք նոր կոդ։');
            }
            if ($row->attempts >= self::MAX_ATTEMPTS) {
                return $this->fail(422, 'TOO_MANY_ATTEMPTS', 'Սխալ փորձերի քանակը սպառված է։ Ուղարկեք նոր կոդ։');
            }

            if (!Hash::check(trim($code), $row->code_hash)) {
                $row->increment('attempts');
                $left = self::MAX_ATTEMPTS - $row->attempts;
                return $left > 0
                    ? $this->fail(422, 'INVALID_CODE', "Կոդը սխալ է։ Մնացել է {$left} փորձ։", ['attempts_left' => $left])
                    : $this->fail(422, 'TOO_MANY_ATTEMPTS', 'Սխալ փորձերի քանակը սպառված է։ Ուղարկեք նոր կոդ։');
            }

            $now = now();
            $row->update(['verified_at' => $now]);
            $client->email_verified_at = $now;
            $client->save();

            return [
                'ok'                => true,
                'status'            => 200,
                'message'           => 'Էլ. փոստը հաստատված է։',
                'email_verified_at' => $now->toDateTimeString(),
            ];
        });
    }

    private function fail(int $status, string $errorCode, string $message, array $extra = []): array
    {
        return ['ok' => false, 'status' => $status, 'error_code' => $errorCode, 'message' => $message] + $extra;
    }
}
