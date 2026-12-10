<?php

namespace App\Enums;

enum PromotionTargetType: string
{
    case Product = 'product';
    case Variant = 'variant';
    case Category = 'category';
    case Brand = 'brand';
    case Store = 'store';
}
