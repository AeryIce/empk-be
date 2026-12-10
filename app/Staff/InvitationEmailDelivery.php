<?php

namespace App\Staff;

use App\Models\StaffInvitation;
use App\Models\StaffInvitationDelivery;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

final class InvitationEmailDelivery
{
    public function __construct(private Invitations $invites, private StaffInvitationMailer $mailer) {}

    public function send(User $actor, string $id, string $key, bool $resend = false): StaffInvitation
    {
        $this->invites->requireSupervisor($actor);
        $digest = hash('sha256', $key);
        $reservation = DB::transaction(function () use ($actor, $id, $digest, $resend) {
            $invite = $this->invites->pending($id);
            $latest = $this->invites->settleInterruptedDelivery($invite);
            abort_if($latest?->status === StaffInvitationDelivery::MANUAL_LINK, 409, 'Use the manual link for this invitation.');
            if ($invite->deliveries()->where('request_digest', $digest)->exists()
                || $latest?->status === 'sending'
                || (! $resend && $latest?->status === 'provider_accepted')) {
                return null;
            }

            abort_if($latest?->status === 'provider_accepted' && $latest->created_at->gt(now()->subSeconds(30)),
                429, 'Wait before sending another invitation email.', ['Retry-After' => '30']);
            abort_if($invite->deliveries()->where('created_at', '>', now()->subMinutes(30))->count() >= 5,
                429, 'Too many delivery attempts.', ['Retry-After' => '1800']);

            $ready = $this->mailer->ready();
            $delivery = $invite->deliveries()->create([
                'requested_by' => $actor->id,
                'request_digest' => $digest,
                'status' => $ready ? 'sending' : 'failed',
                'error_code' => $ready ? null : 'smtp_unavailable',
            ]);
            if (! $ready && $resend) {
                $invite->update(['token_digest' => null, 'expires_at' => null]);
            }

            return $ready ? [$invite, $delivery, $this->invites->issuePendingCode($actor, $invite)] : null;
        }, 3);

        if ($reservation !== null) {
            [$invite, $delivery, $code] = $reservation;
            $accepted = false;
            try {
                $this->mailer->send($invite, $code);
                $accepted = true;
            } catch (Throwable) {
                // Transport exceptions may contain SMTP details. Persist only the fixed error code.
            }
            $this->finish($invite, $delivery, hash('sha256', $code), $accepted);
        }

        return StaffInvitation::with('latestDelivery')->findOrFail($id);
    }

    private function finish(StaffInvitation $invite, StaffInvitationDelivery $delivery, string $issuedDigest, bool $accepted): void
    {
        DB::transaction(function () use ($invite, $delivery, $issuedDigest, $accepted) {
            $current = StaffInvitation::whereKey($invite->id)->lockForUpdate()->firstOrFail();
            $attempt = $current->deliveries()->whereKey($delivery->id)->firstOrFail();
            if ($attempt->status !== 'sending') {
                return;
            }
            $attempt->update([
                'status' => $accepted ? 'provider_accepted' : 'failed',
                'error_code' => $accepted ? null : 'transport_error',
                'provider_accepted_at' => $accepted ? now() : null,
            ]);
            if (! $accepted && $current->token_digest !== null && hash_equals($current->token_digest, $issuedDigest)) {
                $current->update(['token_digest' => null, 'expires_at' => null]);
            }
        }, 3);
    }
}
