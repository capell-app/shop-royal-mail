<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const string TABLE = 'shop_royal_mail_consignments';

    private const string INDEX = 'shop_royal_mail_consignments_reference_unique';

    public function up(): void
    {
        $table = TableName::resolve(self::TABLE);
        if (Schema::hasIndex($table, TableName::namedIndex(self::TABLE, self::INDEX))) {
            return;
        }

        // Two consignments sharing a reference cannot be told apart by Click & Drop, and either may already have a remote
        // order, so they are never renamed or removed here: the operator reconciles them first.
        $duplicates = DB::table($table)->select('order_reference')->groupBy('order_reference')->havingRaw('count(*) > 1')->limit(5)->pluck('order_reference')
            ->map(static fn (mixed $reference): string => is_scalar($reference) ? (string) $reference : '')->all();
        if ($duplicates !== []) {
            throw new RuntimeException('Royal Mail consignments share an order reference (' . implode(', ', $duplicates) . '). Reconcile them against Click & Drop, then run the migration again.');
        }

        // Click & Drop finds a lost order by this reference alone, and Stores can share one account, so it must name one
        // order across every Store. Shop order references were unique across Stores until now, so no row repeats one.
        Schema::table($table, static function (Blueprint $table): void {
            $table->unique('order_reference', TableName::namedIndex(self::TABLE, self::INDEX));
        });
    }

    public function down(): void
    {
        $table = TableName::resolve(self::TABLE);
        if (Schema::hasIndex($table, TableName::namedIndex(self::TABLE, self::INDEX))) {
            Schema::table($table, static function (Blueprint $table): void {
                $table->dropUnique(TableName::namedIndex(self::TABLE, self::INDEX));
            });
        }
    }
};
