<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Capell\Shop\Exceptions\ShopRetentionRequiredException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const string TABLE = 'shop_royal_mail_consignments';

    public function up(): void
    {
        if (TableName::existsAndIsOwned(self::TABLE, basename(__FILE__, '.php'))) {
            return;
        }

        Schema::create(TableName::resolve(self::TABLE), static function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('store_id', 200);
            $table->string('order_id', 64);
            $table->string('order_reference', 40);
            $table->unsignedBigInteger('order_identifier')->nullable();
            $table->text('tracking_number')->nullable();
            $table->string('state', 16);
            $table->timestamps();
            $table->unique(['order_identifier'], TableName::namedIndex(self::TABLE, 'shop_royal_mail_consignments_identifier_unique'));
            $table->unique(['store_id', 'order_id'], TableName::namedIndex(self::TABLE, 'shop_royal_mail_consignments_order_unique'));
            $table->foreign(['store_id', 'order_id'], TableName::namedIndex(self::TABLE, 'shop_royal_mail_consignments_order_fk'))
                ->references(['store_id', 'id'])->on(TableName::resolve('shop_orders'))->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $table = TableName::resolve(self::TABLE);
        if (Schema::hasTable($table) && DB::table($table)->exists()) {
            throw new ShopRetentionRequiredException('Royal Mail consignment history requires a retention workflow before rollback.');
        }

        Schema::dropIfExists($table);
    }
};
