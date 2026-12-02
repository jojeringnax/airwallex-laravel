<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Jojeringnax\AirwallexLaravel\Invoice;
use Jojeringnax\AirwallexLaravel\ModelRegistry;
use Jojeringnax\AirwallexLaravel\Services\InvoiceManager;
use Jojeringnax\AirwallexLaravel\Support\BillableRelation;
use Jojeringnax\AirwallexLaravel\Support\Database;

/**
 * @property string $billable_type
 * @property string $billable_id
 * @property ?string $remote_id
 */
class Customer extends BillingModel
{
    protected $table = 'airwallex_customers';

    protected $casts = ['synced_at' => 'immutable_datetime'];

    protected function immutable(): array
    {
        return [...parent::immutable(), 'billable_type', 'billable_id', 'remote_id'];
    }

    public function billable(): MorphTo
    {
        if (Database::name() === null) {
            return $this->morphTo();
        }

        $type = $this->getAttributeFromArray('billable_type');
        if ($type === null || $type === '') {
            return new BillableRelation($this->newQuery()->setEagerLoads([]), $this, 'billable_id', null, 'billable_type', 'billable');
        }

        $class = static::getActualClassNameForMorph($type);
        $billable = new $class;

        return new BillableRelation($billable->newQuery(), $this, 'billable_id', $billable->getKeyName(), 'billable_type', 'billable');
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(ModelRegistry::class('subscription'), 'customer_id');
    }

    /** @return HasMany<SubscriptionSlot, $this> */
    public function slots(): HasMany
    {
        return $this->hasMany(ModelRegistry::class('subscription_slot'), 'customer_id');
    }

    public function findInvoice(string $id): Invoice
    {
        return app(InvoiceManager::class)->retrieve($this, $id);
    }

    /** @return Collection<int,Invoice> */
    public function invoices(array $query = []): Collection
    {
        return app(InvoiceManager::class)->all($this, $query);
    }
}
