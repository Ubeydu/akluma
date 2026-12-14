<?php

namespace App\Enums;

/**
 * The topic group a FAQ sits under on the public page (#913). Stored as its string value
 * in faqs.category and cast by Faq. The case order is the order the page and the admin
 * list show the groups in.
 */
enum FaqCategory: string
{
    case About = 'about';

    case Plans = 'plans';

    case Reminders = 'reminders';

    case Account = 'account';

    /**
     * The group's heading in the page language.
     */
    public function label(): string
    {
        return __('faq.category.'.$this->value);
    }
}
