<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const string TABLE = 'shop_royal_mail_consignments';

    public function up(): void
    {
        $table = TableName::resolve(self::TABLE);
        if (Schema::hasColumn($table, 'label_claimed_until')) {
            return;
        }

        // Set while one worker fetches the order's label, so an overlapping worker is refused whatever cache it uses.
        Schema::table($table, static function (Blueprint $table): void {
            $table->timestamp('label_claimed_until')->nullable();
        });
    }

    public function down(): void
    {
        $table = TableName::resolve(self::TABLE);
        if (Schema::hasColumn($table, 'label_claimed_until')) {
            Schema::table($table, static function (Blueprint $table): void {
                $table->dropColumn('label_claimed_until');
            });
        }
    }
};
