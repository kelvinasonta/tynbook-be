<?php

namespace Modules\Invoicing\Models;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class DocumentTemplate extends Model
{
    use HasFactory, HasPublicUuid, SoftDeletes;

    public const TYPE_INVOICE = 'invoice';
    public const TYPE_RECEIPT = 'receipt';
    public const TYPE_QUOTATION = 'quotation';
    public const TYPE_PROFORMA = 'proforma';
    public const TYPE_EMAIL = 'email';
    public const TYPE_PAYMENT_REMINDER = 'payment_reminder';
    public const TYPE_CUSTOMER_NOTIFICATION = 'customer_notification';

    public const TYPES = [
        self::TYPE_INVOICE,
        self::TYPE_RECEIPT,
        self::TYPE_QUOTATION,
        self::TYPE_PROFORMA,
        self::TYPE_EMAIL,
        self::TYPE_PAYMENT_REMINDER,
        self::TYPE_CUSTOMER_NOTIFICATION,
    ];

    public const STYLES = [
        'minimal',
        'corporate',
        'modern',
        'elegant',
        'classic',
        'professional',
    ];

    protected $fillable = [
        'business_id',
        'name',
        'type',
        'style',
        'is_default',
        'primary_color',
        'accent_color',
        'show_logo',
        'show_business_details',
        'show_tax_breakdown',
        'show_payment_instructions',
        'show_signature',
        'custom_business_name',
        'custom_address',
        'custom_contact',
        'header_text',
        'payment_instructions',
        'footer_text',
        'signature_name',
        'signature_title',
        'email_subject',
        'body_template',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'show_logo' => 'boolean',
            'show_business_details' => 'boolean',
            'show_tax_breakdown' => 'boolean',
            'show_payment_instructions' => 'boolean',
            'show_signature' => 'boolean',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
