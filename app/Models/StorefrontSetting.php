<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StorefrontSetting extends Model
{
    protected $fillable = [
        'company_id', 'slug', 'custom_domain', 'store_name', 'description',
        'contact_phone', 'contact_email', 'fulfilment_note', 'is_enabled',
        'stock_branch_id', 'stock_branch_name',
        'owner_whatsapp_number', 'store_theme', 'show_unavailable_products',
    ];

    protected $casts = ['is_enabled' => 'boolean', 'show_unavailable_products' => 'boolean'];

    public static function themes(): array
    {
        return [
            'classic' => ['label' => 'Navy & Gold', 'primary' => '#062354', 'deep' => '#041832', 'accent' => '#d7a928'],
            'ocean' => ['label' => 'Blue', 'primary' => '#1d4ed8', 'deep' => '#172554', 'accent' => '#3b82f6'],
            'forest' => ['label' => 'Green', 'primary' => '#166534', 'deep' => '#052e16', 'accent' => '#84cc16'],
            'sunset' => ['label' => 'Orange', 'primary' => '#c2410c', 'deep' => '#431407', 'accent' => '#f97316'],
            'royal' => ['label' => 'Purple', 'primary' => '#6d28d9', 'deep' => '#2e1065', 'accent' => '#a78bfa'],
            'rose' => ['label' => 'Red', 'primary' => '#b91c1c', 'deep' => '#450a0a', 'accent' => '#ef4444'],
            'sand' => ['label' => 'Golden', 'primary' => '#8a5a00', 'deep' => '#4a2d00', 'accent' => '#f4b400'],
            'midnight' => ['label' => 'Charcoal', 'primary' => '#334155', 'deep' => '#0f172a', 'accent' => '#64748b'],
            'teal' => ['label' => 'Teal', 'primary' => '#0f766e', 'deep' => '#042f2e', 'accent' => '#2dd4bf'],
            'crimson' => ['label' => 'Crimson', 'primary' => '#9f1239', 'deep' => '#4c0519', 'accent' => '#e11d48'],
            'jade' => ['label' => 'Jade & Pearl', 'primary' => '#0b674e', 'deep' => '#073a30', 'accent' => '#65d6ab'],
            'mulberry' => ['label' => 'Mulberry & Blush', 'primary' => '#792854', 'deep' => '#42142d', 'accent' => '#ed9abb'],
            'indigo' => ['label' => 'Indigo & Ice', 'primary' => '#3b429d', 'deep' => '#202455', 'accent' => '#a4bdf9'],
            'copper' => ['label' => 'Copper & Clay', 'primary' => '#8b452c', 'deep' => '#4c251a', 'accent' => '#f0ac7c'],
            'espresso' => ['label' => 'Espresso & Cream', 'primary' => '#674233', 'deep' => '#352018', 'accent' => '#e7c5a3'],
            'coral' => ['label' => 'Coral & Navy', 'primary' => '#204266', 'deep' => '#112741', 'accent' => '#ff9a89'],
            'olive' => ['label' => 'Olive & Lemon', 'primary' => '#536026', 'deep' => '#303916', 'accent' => '#dce76f'],
            'glacier' => ['label' => 'Glacier & Slate', 'primary' => '#14627c', 'deep' => '#16394d', 'accent' => '#88dcf5'],
        ];
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return array{phone: ?string, whatsapp: ?string, sms: ?string, email: ?string}
     */
    public function orderContact(): array
    {
        $company = Company::withoutGlobalScope('tenant')
            ->select(['id', 'user_id', 'owner_id', 'phone', 'email'])
            ->find($this->company_id);
        $ownerIds = collect([$company?->user_id, $company?->owner_id])
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $owners = $ownerIds->isEmpty()
            ? collect()
            : User::query()->whereIn('id', $ownerIds)->get(['id', 'phone', 'email'])->keyBy('id');
        $ownerPhone = $ownerIds
            ->map(fn ($id) => $owners->get($id)?->phone)
            ->first(fn ($phone) => filled($phone));
        $ownerEmail = $ownerIds
            ->map(fn ($id) => $owners->get($id)?->email)
            ->first(fn ($email) => filled($email));

        $phone = collect([
            $ownerPhone,
            $this->owner_whatsapp_number,
            $company?->phone,
            $this->contact_phone,
        ])->first(fn ($value) => filled($value));
        $whatsapp = $this->whatsappRecipient($ownerPhone)
            ?: $this->whatsappRecipient($this->owner_whatsapp_number);

        if (! $whatsapp) {
            foreach ([$company?->phone, $this->contact_phone] as $candidate) {
                $whatsapp = $this->whatsappRecipient($candidate);
                if ($whatsapp) {
                    break;
                }
            }
        }

        $email = collect([$ownerEmail, $this->contact_email, $company?->email])
            ->map(fn ($value) => trim((string) $value))
            ->first(fn ($value) => filter_var($value, FILTER_VALIDATE_EMAIL) !== false);

        return [
            'phone' => filled($phone) ? trim((string) $phone) : null,
            'whatsapp' => $whatsapp,
            'sms' => $this->smsRecipient(filled($phone) ? (string) $phone : null),
            'email' => $email ?: null,
        ];
    }

    private function whatsappRecipient(?string $phone): ?string
    {
        $phone = trim((string) $phone);
        $hasInternationalPrefix = str_starts_with($phone, '+') || str_starts_with($phone, '00');
        if ($phone === '' || ! $hasInternationalPrefix) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
    }

    private function smsRecipient(?string $phone): ?string
    {
        $phone = trim((string) $phone);
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) < 7 || strlen($digits) > 15) {
            return null;
        }

        if (str_starts_with($phone, '00')) {
            return '+' . substr($digits, 2);
        }

        return str_starts_with($phone, '+') ? '+' . $digits : $digits;
    }
}
