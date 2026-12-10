<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_invitation_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('invitation_id')->constrained('staff_invitations')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('request_digest', 64);
            $table->string('status', 24);
            $table->string('error_code', 32)->nullable();
            $table->timestamp('provider_accepted_at')->nullable();
            $table->timestamps();
            $table->unique(['invitation_id', 'request_digest'], 'staff_invite_delivery_request_unique');
            $table->index(['invitation_id', 'created_at'], 'staff_invite_delivery_time_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_invitation_deliveries');
    }
};
