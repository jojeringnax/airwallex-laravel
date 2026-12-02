<?php

declare(strict_types=1);

namespace Jojeringnax\AirwallexLaravel\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Jojeringnax\AirwallexLaravel\Models\Customer;

/**
 * @internal A billable belongs to the host application's database connection.
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Customer
 *
 * @extends MorphTo<TRelatedModel, TDeclaringModel>
 */
final class BillableRelation extends MorphTo
{
    /** @param string $type */
    public function createModelByType($type): Model
    {
        $class = Model::getActualClassNameForMorph($type);

        return new $class;
    }
}
