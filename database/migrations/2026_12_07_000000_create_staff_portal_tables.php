<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('audience', 16);
            $table->string('token_digest', 64)->unique();
            $table->string('csrf_digest', 64);
            $table->timestamp('expires_at')->index();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
        Schema::create('organization_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $this->scope($table);
            $table->string('role', 24);
            $table->foreignId('granted_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('activated_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'school_id']);
            $table->unique(['user_id', 'foundation_id']);
        });
        Schema::create('staff_invitations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $this->scope($table);
            $table->string('name', 120);
            $table->string('email');
            $table->foreignId('target_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('issued_by')->constrained('users')->restrictOnDelete();
            $table->string('pending_key', 64)->nullable()->unique();
            $table->string('token_digest', 64)->nullable()->unique();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
        Schema::create('organization_profiles', function (Blueprint $table) {
            $table->id();
            $this->scope($table);
            $table->unsignedInteger('version')->default(0);
            $table->string('status', 24)->default('draft')->index();
            $table->jsonb('draft');
            $table->text('feedback')->nullable();
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique('school_id');
            $table->unique('foundation_id');
        });
        Schema::create('profile_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained('organization_profiles')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('status', 24);
            $table->jsonb('snapshot')->nullable();
            $table->text('feedback')->nullable();
            $table->string('submit_key_digest', 64)->nullable();
            $table->unsignedInteger('request_version')->nullable();
            $table->timestamps();
            $table->unique(['profile_id', 'version']);
            $table->unique(['profile_id', 'actor_id', 'submit_key_digest']);
        });
        Schema::create('staff_audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 32);
            $table->uuid('invitation_id')->nullable()->references('id')->on('staff_invitations')->restrictOnDelete();
            $table->foreignId('membership_id')->nullable()->constrained('organization_memberships')->restrictOnDelete();
            $table->timestamp('created_at');
        });

        // PostgreSQL also enforces the scope invariant independently of the application.
        if (DB::connection()->getDriverName() === 'pgsql') {
            foreach (['organization_memberships', 'staff_invitations', 'organization_profiles'] as $table) {
                DB::statement("ALTER TABLE $table ADD CONSTRAINT ${table}_one_scope CHECK ((school_id IS NULL) <> (foundation_id IS NULL))");
            }
            DB::statement("ALTER TABLE organization_memberships ADD CONSTRAINT membership_scope_role CHECK ((school_id IS NOT NULL AND role = 'school_admin') OR (foundation_id IS NOT NULL AND role = 'foundation_admin'))");
        }
    }

    private function scope(Blueprint $table): void
    {
        $table->foreignId('school_id')->nullable()->constrained()->restrictOnDelete();
        $table->foreignId('foundation_id')->nullable()->constrained()->restrictOnDelete();
    }

    public function down(): void
    {
        foreach (['staff_audit_events', 'profile_revisions', 'organization_profiles', 'staff_invitations', 'organization_memberships', 'staff_sessions'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
