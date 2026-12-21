<?php

namespace Modules\Crm\Support;

class EscalationCategory
{
    public const ACCOUNTING = 'accounting';

    public const DIGITAL_ACCOUNTS = 'digital_accounts';

    public const PHYSICAL_PRODUCTS = 'physical_products';

    public const ADMINISTRATION_CONTACT = 'administration_contact';

    public const GENERAL = 'general';

    /**
     * @return list<string>
     */
    public static function slugs(): array
    {
        return [
            self::ACCOUNTING,
            self::DIGITAL_ACCOUNTS,
            self::PHYSICAL_PRODUCTS,
            self::ADMINISTRATION_CONTACT,
            self::GENERAL,
        ];
    }

    public static function isValid(?string $slug): bool
    {
        return is_string($slug) && in_array($slug, self::slugs(), true);
    }

    public static function normalize(?string $slug): string
    {
        return self::isValid($slug) ? $slug : self::GENERAL;
    }

    public static function isAccounting(?string $slug): bool
    {
        return $slug === self::ACCOUNTING;
    }

    /**
     * @return array<string, string>
     */
    public static function dropdown(bool $addNone = false): array
    {
        $options = [
            self::ACCOUNTING => __('crm::lang.escalation_category_accounting'),
            self::DIGITAL_ACCOUNTS => __('crm::lang.escalation_category_digital_accounts'),
            self::PHYSICAL_PRODUCTS => __('crm::lang.escalation_category_physical_products'),
            self::ADMINISTRATION_CONTACT => __('crm::lang.escalation_category_administration_contact'),
            self::GENERAL => __('crm::lang.escalation_category_general'),
        ];

        if ($addNone) {
            $options = ['' => __('messages.all')] + $options;
        }

        return $options;
    }

    public static function label(?string $slug): string
    {
        $options = self::dropdown();

        return $options[self::normalize($slug)] ?? $options[self::GENERAL];
    }
}
