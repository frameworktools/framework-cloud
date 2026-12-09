<?php

use App\Support\EmailClaims;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Unverified accounts someone has used may hold an address changed in
     * before it had to be confirmed. Their addresses wait in pending_email
     * until their holders confirm them. See App\Support\EmailClaims.
     */
    public function up(): void
    {
        EmailClaims::release(DB::table('users'));
    }

    /** Released addresses stay released: restoring them would reopen the claim. */
    public function down(): void {}
};
