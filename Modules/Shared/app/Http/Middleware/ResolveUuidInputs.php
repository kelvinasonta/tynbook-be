<?php

namespace Modules\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ResolveUuidInputs
{
    /**
     * Map request foreign-key field names to their database table.
     *
     * @var array<string, string>
     */
    private const FIELD_TO_TABLE = [
        'customer_id' => 'customers',
        'template_id' => 'document_templates',
        'invoice_id' => 'invoices',
        'quote_id' => 'invoices',
        'catalog_item_id' => 'catalog_items',
        'user_id' => 'users',
        'assigned_to' => 'users',
        'owner_id' => 'users',
        'assignee_id' => 'users',
        'reviewer_id' => 'users',
        'manager_id' => 'users',
        'role_id' => 'roles',
        'business_id' => 'businesses',
        'payment_id' => 'payments',
        'receipt_id' => 'receipts',
        'recurring_invoice_id' => 'recurring_invoices',
        'rule_id' => 'chaser_rules',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $input = $request->all();
        if ($input !== []) {
            $resolved = $this->resolveArray($input);
            if ($resolved !== $input) {
                $request->merge($resolved);
            }
        }

        return $next($request);
    }

    /**
     * @param  array<string|int, mixed>  $data
     * @return array<string|int, mixed>
     */
    private function resolveArray(array $data): array
    {
        if (
            ($data['entity_type'] ?? null) === 'customer'
            && isset($data['entity_id'])
            && is_string($data['entity_id'])
        ) {
            $trimmedEntity = trim($data['entity_id']);
            if ($trimmedEntity !== '' && (Str::isUuid($trimmedEntity) || Str::isUlid($trimmedEntity))) {
                $customerId = DB::table('customers')->where('uuid', $trimmedEntity)->value('id');
                if ($customerId !== null) {
                    $data['entity_id'] = (int) $customerId;
                }
            }
        }

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->resolveArray($value);
                continue;
            }

            if (! is_string($key) || ! isset(self::FIELD_TO_TABLE[$key]) || ! is_string($value)) {
                continue;
            }

            $trimmed = trim($value);
            if ($trimmed === '' || (! Str::isUuid($trimmed) && ! Str::isUlid($trimmed))) {
                continue;
            }

            $table = self::FIELD_TO_TABLE[$key];
            $id = DB::table($table)->where('uuid', $trimmed)->value('id');
            if ($id !== null) {
                $data[$key] = (int) $id;
            }
        }

        return $data;
    }
}
