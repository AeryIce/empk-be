<?php

namespace App\Staff;

use App\Models\StaffInvitation;
use Illuminate\Mail\MailManager;
use RuntimeException;

class StaffInvitationMailer
{
    public function ready(): bool
    {
        $smtp = config('mail.mailers.smtp');
        $host = strtolower(trim((string) ($smtp['host'] ?? '')));
        $port = (int) ($smtp['port'] ?? 0);
        $scheme = $smtp['scheme'] ?? ($port === 465 ? 'smtps' : 'smtp');
        $sender = config('mail.from.address');
        $origin = parse_url((string) config('staff.origin'));

        return config('mail.default') === 'smtp'
            && ($smtp['transport'] ?? null) === 'smtp'
            && blank($smtp['url'] ?? null)
            && ! in_array($host, ['', '127.0.0.1', 'localhost', '::1'], true)
            && in_array($scheme, ['smtp', 'smtps'], true) && $port > 0 && $port <= 65535
            && filled($smtp['username'] ?? null) && filled($smtp['password'] ?? null)
            && filter_var($sender, FILTER_VALIDATE_EMAIL) !== false && $sender !== 'hello@example.com'
            && ($origin['scheme'] ?? null) === 'https' && ! empty($origin['host'])
            && ! array_intersect(['user', 'pass', 'path', 'query', 'fragment'], array_keys($origin));
    }

    public function send(StaffInvitation $invite, string $code): void
    {
        if (! $this->ready()) {
            throw new RuntimeException('The invitation SMTP transport is unavailable.');
        }
        $config = array_replace(config('mail.mailers.smtp'), ['require_tls' => true, 'verify_peer' => true, 'timeout' => 12]);
        $mailer = app(MailManager::class)->build($config);
        $mailer->alwaysFrom(config('mail.from.address'), config('mail.from.name'));
        $scope = $invite->scope();
        $sent = $mailer->send(['text' => 'staff-invitation-mail'], [
            'institution' => $scope->identity()['name'],
            'role' => $scope->kind === 'school' ? 'Petugas TU Sekolah' : 'Petugas Yayasan / LPK',
            'portal' => config('staff.origin').'/portal/undangan',
            'code' => $code,
            'expires' => $invite->expires_at->utc()->format('d M Y H:i').' UTC',
            'existing' => $invite->target_user_id !== null,
        ], function ($message) use ($invite) {
            $message->to($invite->email)->subject('Undangan Portal Petugas eMPK');
        });

        if ($sent === null) {
            throw new RuntimeException('The SMTP transport did not accept the invitation.');
        }
    }
}
