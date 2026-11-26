<?php

namespace Webkul\Sales\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Webkul\BookingProduct\Models\BookingProxy;
use Webkul\Product\Type\AbstractType;
use Webkul\Sales\Contracts\OrderItem as OrderItemContract;
use Webkul\Sales\Database\Factories\OrderItemFactory;

class OrderItem extends Model implements OrderItemContract
{
    use HasFactory;

    /**
     * Define the guarded property.
     *
     * @var array
     */
    protected $guarded = [
        'id',
        'child',
        'children',
        'created_at',
        'updated_at',
    ];

    /**
     * Casts the additional column to the model.
     *
     * @var array
     */
    protected $casts = [
        'additional' => 'array',
    ];

    /**
     * Define the type instance
     *
     * @var mixed
     */
    protected $typeInstance;

    /**
     * Retrieve type instance
     */
    public function getTypeInstance(): AbstractType
    {
        if ($this->typeInstance) {
            return $this->typeInstance;
        }

        $type = $this->type ?: 'simple';
        $class = config('product_types.'.$type.'.class') ?? config('product_types.simple.class');

        $this->typeInstance = app($class);

        if ($this->product) {
            $this->typeInstance->setProduct($this->product);
        }

        return $this->typeInstance;
    }

    public function isStockable(): bool
    {
        return $this->getTypeInstance()->isStockable();
    }

    /**
     * Checks if new shipment is allowed or not
     */
    public function canShip(): bool
    {
        if (! $this->isStockable()) {
            return false;
        }

        if ($this->qty_to_ship > 0) {
            return true;
        }

        return false;
    }

    /**
     * Get remaining qty for shipping.
     */
    public function getQtyToShipAttribute()
    {
        if (! $this->isStockable()) {
            return 0;
        }

        return $this->qty_ordered - $this->qty_shipped - $this->qty_refunded - $this->qty_canceled;
    }

    /**
     * Checks if new invoice is allow or not
     */
    public function canInvoice()
    {
        if ($this->qty_to_invoice > 0) {
            return true;
        }

        return false;
    }

    /**
     * Get remaining qty for invoice.
     */
    public function getQtyToInvoiceAttribute()
    {
        return $this->qty_ordered - $this->qty_invoiced - $this->qty_canceled;
    }

    /**
     * Checks if this item can be cancelled.
     *
     * @param  bool  $force  When true, customer-facing cancellation policies
     *                       are ignored (admin override). Quantity/state
     *                       checks still apply.
     */
    public function canCancel(bool $force = false): bool
    {
        if ($this->qty_to_cancel <= 0) {
            return false;
        }

        return $force || $this->isCancelableByCustomer();
    }

    /**
     * Checks whether this item respects customer-facing cancellation policies.
     * Returns false when a per-item restriction is in effect (currently only
     * the booking `allow_cancellation` snapshot); returns true otherwise.
     *
     * Future item types that introduce their own restrictions should extend
     * this method — all cancel call sites flow through it, so adding a case
     * here updates every consumer at once.
     */
    public function isCancelableByCustomer(): bool
    {
        if (
            $this->booking
            && ! $this->booking->allow_cancellation
        ) {
            return false;
        }

        return true;
    }

    /**
     * Get remaining qty for cancel.
     */
    public function getQtyToCancelAttribute()
    {
        return $this->qty_ordered - $this->qty_canceled - $this->qty_invoiced;
    }

    /**
     * Get remaining qty for refund.
     */
    public function getQtyToRefundAttribute()
    {
        return $this->qty_invoiced - $this->qty_refunded;
    }

    /**
     * Get the order record associated with the order item.
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OrderProxy::modelClass());
    }

    /**
     * Get product image URL with smart fallback to VIZE resin formulations and catalog.
     */
    public function getProductImageUrlAttribute(): string
    {
        if ($this->product && ! empty($this->product->base_image_url)) {
            return $this->product->base_image_url;
        }

        $name = $this->name ?? '';
        $lower = strtolower($name);

        if (str_contains($lower, 'primax') || str_contains($lower, 'primex')) return '/rasin-product/Vize PrimeX.png';
        if (str_contains($lower, 'epowrap pro')) return '/rasin-product/Vize EpoWrap Pro.png';
        if (str_contains($lower, 'epowrap max')) return '/rasin-product/Vize EpoWrap Max.png';
        if (str_contains($lower, 'epowrap')) return '/rasin-product/Vize EpoWrap.png';
        if (str_contains($lower, 'screed')) return '/rasin-product/Vize Screed Max.png';
        if (str_contains($lower, 'rockhard')) return '/rasin-product/Vize RockHard.png';
        if (str_contains($lower, 'aspartic')) return '/rasin-product/Vize Aspartic Max.png';
        if (str_contains($lower, 'urethane')) return '/rasin-product/Vize Urethane Max.png';
        if (str_contains($lower, 'cast')) return '/rasin-product/Vize Cast Max.png';
        if (str_contains($lower, 'topcoat') || str_contains($lower, 'coat') || str_contains($lower, 'art')) return '/rasin-product/Vize Art Max.png';
        if (str_contains($lower, 'nano')) return '/rasin-product/Vize Nano.png';
        if (str_contains($lower, 'pigment') || str_contains($lower, 'trio') || str_contains($lower, 'teal') || str_contains($lower, 'copper')) return '/colors/Petrol Teal.png';

        if ($this->product_id) {
            $resin = \Illuminate\Support\Facades\DB::table('vize_resins')->where('id', $this->product_id)->first();
            if ($resin && ! empty($resin->images)) {
                $imgs = json_decode($resin->images, true);
                if (is_array($imgs) && ! empty($imgs[0])) {
                    return $imgs[0];
                }
            }
        }

        return '/bucket.png';
    }

    /**
     * Get the product record associated with the order item.
     */
    public function product(): MorphTo
    {
        if (empty($this->product_type) && ! empty($this->product_id)) {
            $this->product_type = \Webkul\Product\Models\ProductProxy::modelClass();
        }

        if (empty($this->product_type)) {
            return $this->morphInstanceTo(
                \Webkul\Product\Models\ProductProxy::modelClass(),
                __FUNCTION__,
                'product_type',
                'product_id',
                'id'
            )->whereRaw('1 = 0');
        }

        return $this->morphTo();
    }

    /**
     * Get the child item record associated with the order item.
     */
    public function child(): HasOne
    {
        return $this->hasOne(OrderItemProxy::modelClass(), 'parent_id');
    }

    /**
     * Get the parent item record associated with the order item.
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * Get the children items.
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * Get the invoice items record associated with the order item.
     */
    public function invoice_items(): HasMany
    {
        return $this->hasMany(InvoiceItemProxy::modelClass());
    }

    /**
     * Get the shipment items record associated with the order item.
     */
    public function shipment_items(): HasMany
    {
        return $this->hasMany(ShipmentItemProxy::modelClass());
    }

    /**
     * Get the refund items record associated with the order item.
     */
    public function refund_items(): HasMany
    {
        return $this->hasMany(RefundItemProxy::modelClass());
    }

    /**
     * Returns configurable option html
     */
    public function downloadable_link_purchased(): HasMany
    {
        return $this->hasMany(DownloadableLinkPurchasedProxy::modelClass());
    }

    /**
     * Get the booking record associated with this order item (for booking type products).
     */
    public function booking(): HasOne
    {
        return $this->hasOne(BookingProxy::modelClass());
    }

    public function toArray(): array
    {
        $array = parent::toArray();

        if (! $this->id) {
            return $array;
        }

        $array['qty_to_ship'] = $this->qty_to_ship;

        $array['qty_to_invoice'] = $this->qty_to_invoice;

        $array['qty_to_cancel'] = $this->qty_to_cancel;

        $array['qty_to_refund'] = $this->qty_to_refund;

        if ($this->type == 'downloadable') {
            $array['downloadable_links'] = $this->downloadable_link_purchased;
        }

        return $array;
    }

    /**
     * Create a new factory instance for the model.
     */
    protected static function newFactory(): Factory
    {
        return OrderItemFactory::new();
    }
}
