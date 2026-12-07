<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Staff\Invitations;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class IssueStaffInvitation extends Command
{
    protected $signature = 'staff:issue-invitation {invitation : Pending invitation UUID} {--actor= : Authorized MPK operator user ID}';

    protected $description = 'Issue or reissue a staff invitation in a private, unrecorded terminal';

    public function handle(Invitations $invitations): int
    {
        if (! $this->input->isInteractive() || ! stream_isatty(STDIN) || ! stream_isatty(STDOUT)) {
            $this->error('A private interactive terminal is required.');

            return self::FAILURE;
        }
        $id = (string) $this->argument('invitation');
        $actor = User::find((int) $this->option('actor'));
        if (! Str::isUuid($id) || ! $actor?->canManagePanelContent()) {
            $this->error('Invalid invitation or operator.');

            return self::FAILURE;
        }
        if (! $this->confirm('I verified the recipient and scope, this terminal is unrecorded, and I can hand off the code privately now')) {
            return self::FAILURE;
        }

        try {
            $token = $invitations->issueForPrivateHandoff($actor, $id);
        } catch (HttpExceptionInterface|\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->error('The invitation is unavailable or you are not authorized.');

            return self::FAILURE;
        } catch (\Throwable) {
            $this->error('Issuance failed. Review the audit status before reissuing.');

            return self::FAILURE;
        }
        // Direct terminal output keeps the delivery code out of Laravel logs and HTTP responses.
        fwrite(STDOUT, $token.PHP_EOL);

        return self::SUCCESS;
    }
}
