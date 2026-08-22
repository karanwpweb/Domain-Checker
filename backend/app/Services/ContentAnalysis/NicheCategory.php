<?php

namespace App\Services\ContentAnalysis;

/**
 * Fixed taxonomy the classifier must choose from, alongside the freeform niche label.
 *
 * Why both: the freeform label ("WordPress Plugins & AI Tools") is what a human wants
 * to read, but it is unusable as a rule input — no string match reliably maps it to
 * "web development". Qualification rules key off this enum instead, so an approved-niche
 * list stays stable no matter how the model phrases the label.
 */
enum NicheCategory: string
{
    case SoftwareDevelopment = 'software_development';
    case WebDesignDevelopment = 'web_design_development';
    case TechnologyGeneral = 'technology_general';
    case MarketingSeo = 'marketing_seo';
    case BusinessFinance = 'business_finance';
    case Ecommerce = 'ecommerce';
    case NewsMedia = 'news_media';
    case HealthWellness = 'health_wellness';
    case FoodCooking = 'food_cooking';
    case TravelLifestyle = 'travel_lifestyle';
    case HomeGarden = 'home_garden';
    case Education = 'education';
    case EntertainmentSports = 'entertainment_sports';
    case Other = 'other';

    /**
     * @return string[]
     */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::SoftwareDevelopment => 'Software Development',
            self::WebDesignDevelopment => 'Web Design & Development',
            self::TechnologyGeneral => 'Technology (general)',
            self::MarketingSeo => 'Marketing & SEO',
            self::BusinessFinance => 'Business & Finance',
            self::Ecommerce => 'E-commerce',
            self::NewsMedia => 'News & Media',
            self::HealthWellness => 'Health & Wellness',
            self::FoodCooking => 'Food & Cooking',
            self::TravelLifestyle => 'Travel & Lifestyle',
            self::HomeGarden => 'Home & Garden',
            self::Education => 'Education',
            self::EntertainmentSports => 'Entertainment & Sports',
            self::Other => 'Other / unclassified',
        };
    }
}
