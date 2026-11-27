<?php

declare(strict_types=1);

namespace Capell\ShopRoyalMail\Models;

use Capell\Core\Support\TableName;
use Capell\Shop\Exceptions\ShopDomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Override;

/**
 * One Royal Mail Click & Drop order for one Shop order. The row is claimed before Royal Mail is called, so a lost
 * response is found again by its reference instead of being created twice.
 *
 * @property string $id
 * @property string $store_id
 * @property string $order_id
 * @property string $order_reference
 * @property int|null $order_identifier
 * @property Carbon|null $label_claimed_until
 * @property string|null $tracking_number
 * @property string $state
 */
final class ShopRoyalMailConsignment extends Model
{
    public const string CLAIMED = 'claimed';

    public const string CREATED = 'created';

    public const string DISPATCHED = 'dispatched';

    public $incrementing = false;

    protected $table = 'shop_royal_mail_consignments';

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = ['order_identifier', 'tracking_number'];

    #[Override]
    public function getTable(): string
    {
        return TableName::resolve(parent::getTable());
    }

    #[Override]
    protected static function booted(): void
    {
        self::updating(static function (self $consignment): void {
            $changed = array_keys($consignment->getDirty());
            $settled = array_diff($changed, ['order_identifier', 'tracking_number', 'state', 'updated_at']);
            if ($settled !== [] || ($consignment->isDirty('order_identifier') && $consignment->getRawOriginal('order_identifier') !== null)) {
                throw new ShopDomainException('Recorded Royal Mail consignment facts cannot be changed.');
            }
        });
        self::deleting(static fn () => throw new ShopDomainException('Recorded Royal Mail consignment history cannot be deleted.'));
    }

    /** @return array<string, string> */
    #[Override]
    protected function casts(): array
    {
        return ['tracking_number' => 'encrypted', 'order_identifier' => 'integer'];
    }
}
