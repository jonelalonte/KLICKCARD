<?php
// =====================================================
// KLICKCARD — HOMEPAGE WITH SHOPEE-STYLE PROMO SLIDER
// File: index.php
// =====================================================

ob_start();
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$configFile = __DIR__ . '/config/firebase.php';
if (file_exists($configFile)) {
    require_once $configFile;
}

$isLoggedIn = !empty($_SESSION['user_id']);
$currentRole = strtolower(trim((string) ($_SESSION['user_role'] ?? ($_SESSION['role'] ?? ''))));
$userName = trim((string) ($_SESSION['user_name'] ?? ''));
$userName = $userName !== '' ? $userName : 'KlickMo Member';
$cardStatus = (string) ($_SESSION['card_status'] ?? 'none');
$discountPercent = (int) ($_SESSION['discount_percent'] ?? 0);

// Subukang kunin ang promos mula sa Firebase RTDB; may fallback kung wala pa
$promos = [];
$promoRes = function_exists('firebaseRequest')
    ? firebaseRequest('promos', 'GET')
    : ['ok' => false, 'data' => null];

if (!empty($promoRes['ok']) && is_array($promoRes['data']) && !empty($promoRes['data'])) {
    foreach ($promoRes['data'] as $key => $item) {
        if (!is_array($item)) {
            continue;
        }
        if (isset($item['status']) && strtolower((string) $item['status']) !== 'active') {
            continue;
        }
        $promos[] = [
            'id' => (string) ($item['id'] ?? $key),
            'merchant' => (string) ($item['merchant'] ?? 'Partner Merchant'),
            'category' => (string) ($item['category'] ?? 'Retail & Dining'),
            'badge' => (string) ($item['badge'] ?? '10% OFF'),
            'title' => (string) ($item['title'] ?? 'Special Discount'),
            'description' => (string) ($item['description'] ?? 'Exclusive discount for KLICKCard members.'),
            'valid_until' => (string) ($item['valid_until'] ?? 'Ongoing'),
            'image' => (string) ($item['image_url'] ?? ($item['image'] ?? ''))
        ];
    }
}

if (empty($promos)) {
    $promos = [
        [
            'id' => 'promo-1',
            'merchant' => 'Brew & Bite Cafe',
            'category' => 'Food & Drinks',
            'badge' => '10% OFF',
            'title' => 'Morning Coffee & Pastry Bundle',
            'description' => 'Ipakita ang iyong KLICKCard sa counter para sa 10% member discount sa selected drinks at pastries.',
            'valid_until' => 'Dec 31, 2026',
            'image' => 'https://images.unsplash.com/photo-1509042239860-f550ce710b93?auto=format&fit=crop&w=800&q=80'
        ],
        [
            'id' => 'promo-2',
            'merchant' => 'KlickMart Essentials',
            'category' => 'Groceries & Goods',
            'badge' => '5% Cashback',
            'title' => 'Everyday Shopping Rewards',
            'description' => 'Mag-ipon ng member perks at discounts sa piling grocery at household items.',
            'valid_until' => 'Ongoing',
            'image' => 'https://images.unsplash.com/photo-1542838132-92c53300491e?auto=format&fit=crop&w=800&q=80'
        ],
        [
            'id' => 'promo-3',
            'merchant' => 'StyleHub & Lifestyle',
            'category' => 'Lifestyle',
            'badge' => '₱200 OFF',
            'title' => 'Member Apparel & Gear Promo',
            'description' => 'Special member markdown sa piling items kapag na-verify ang iyong account o card.',
            'valid_until' => 'Limited Offer',
            'image' => 'https://images.unsplash.com/photo-1441986300917-64674bd600d8?auto=format&fit=crop&w=800&q=80'
        ]
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>KLICKCard | Merchant Promos &amp; Member Rewards</title>
    <style>
        :root {
            --purple-dark: #1B1130;
            --purple-deep: #22173B;
            --purple-main: #4C248A;
            --purple-bright: #6D28D9;
            --purple-hover: #371868;
            --yellow: #FACC15;
            --yellow-gold: #F5C518;
            --yellow-dark: #D4A307;
            --bg-white: #FFFFFF;
            --bg-soft: #FAF7FF;
            --text-main: #231934;
            --text-muted: #6E6482;
            --border: #E4DFF0;
        }

        *, *::before, *::after {
            box-sizing: border-box;
        }

        body.km-page {
            background-color: var(--bg-white);
            color: var(--text-main);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            overflow-x: hidden;
        }

        .km-main {
            flex: 1;
        }

        /* =====================================================
           SHOPEE-STYLE PROMO SLIDER ADS BANNER
        ===================================================== */
        .km-ads-wrap {
            background: linear-gradient(180deg, #f3eefc 0%, #faf8fe 100%);
            border-bottom: 1px solid var(--border);
            padding: 20px 0 26px;
        }

        .km-ads-grid {
            display: grid;
            grid-template-columns: 2.15fr 1fr;
            gap: 14px;
            align-items: stretch;
        }

        .km-carousel {
            position: relative;
            border-radius: 16px;
            overflow: hidden;
            background: var(--purple-dark);
            box-shadow: 0 14px 32px rgba(27, 17, 48, 0.16);
            border: 1.5px solid rgba(245, 197, 24, 0.45);
            min-height: 295px;
        }

        .km-carousel-track {
            display: flex;
            height: 100%;
            transition: transform 0.5s cubic-bezier(0.25, 1, 0.5, 1);
            will-change: transform;
        }

        .km-ad-slide {
            position: relative;
            min-width: 100%;
            height: 100%;
            min-height: 295px;
            display: grid;
            grid-template-columns: 1.15fr 0.85fr;
            align-items: center;
            gap: 18px;
            padding: 28px 54px;
            color: #FFFFFF;
            overflow: hidden;
        }

        .km-ad-slide::after {
            content: "";
            position: absolute;
            right: -60px;
            bottom: -80px;
            width: 240px;
            height: 240px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(245, 197, 24, 0.25), transparent 70%);
            pointer-events: none;
        }

        .km-ad-1 { background: linear-gradient(125deg, #1b0e36 0%, #4c248a 58%, #7338c9 100%); }
        .km-ad-2 { background: linear-gradient(125deg, #6d1428 0%, #b82941 60%, #e04f64 100%); }
        .km-ad-3 { background: linear-gradient(125deg, #0f3647 0%, #16697a 60%, #1f9d97 100%); }
        .km-ad-4 { background: linear-gradient(125deg, #3c2408 0%, #8c5811 60%, #c9861c 100%); }

        .km-ad-copy {
            position: relative;
            z-index: 2;
        }

        .km-ad-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: var(--yellow);
            color: #1B1130;
            font-size: 11px;
            font-weight: 900;
            letter-spacing: 0.8px;
            text-transform: uppercase;
            padding: 5px 11px;
            border-radius: 6px;
            margin-bottom: 12px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.2);
        }

        .km-ad-headline {
            font-size: clamp(26px, 3.1vw, 38px);
            font-weight: 900;
            line-height: 1.06;
            letter-spacing: -0.5px;
            margin: 0 0 10px;
        }

        .km-ad-headline span {
            color: var(--yellow);
            text-shadow: 0 2px 10px rgba(0, 0, 0, 0.25);
        }

        .km-ad-desc {
            font-size: 13.5px;
            line-height: 1.55;
            color: rgba(255, 255, 255, 0.92);
            margin: 0 0 18px;
            max-width: 390px;
        }

        .km-ad-btns {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
        }

        .km-ad-cta {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: linear-gradient(180deg, #FDE047 0%, #FACC15 100%);
            color: #1B1130;
            border: 1px solid #EAB308;
            font-size: 12.5px;
            font-weight: 900;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            padding: 10px 18px;
            border-radius: 8px;
            text-decoration: none;
            box-shadow: 0 4px 12px rgba(250, 204, 21, 0.3);
            transition: transform 0.18s ease, background-color 0.18s ease;
        }

        .km-ad-cta:hover {
            background: linear-gradient(180deg, #FEF08A 0%, #EAB308 100%);
            color: #1B1130;
            transform: translateY(-1px);
        }

        .km-ad-cta-alt {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #FFFFFF;
            color: #2E1065;
            border: 1.5px solid #FFFFFF;
            font-size: 12.5px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            padding: 10px 16px;
            border-radius: 8px;
            text-decoration: none;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.2);
            transition: transform 0.18s ease, background-color 0.18s ease;
        }

        .km-ad-cta-alt:hover {
            background: #F3E8FF;
            color: #1B1130;
            transform: translateY(-1px);
        }

        .km-ad-visual {
            position: relative;
            z-index: 2;
        }

        .km-ad-img {
            width: 100%;
            height: 215px;
            object-fit: cover;
            border-radius: 12px;
            border: 2.5px solid rgba(255, 255, 255, 0.25);
            box-shadow: 0 12px 26px rgba(0, 0, 0, 0.3);
            display: block;
        }

        .km-ad-sticker {
            position: absolute;
            top: -10px;
            right: -8px;
            background: var(--yellow);
            color: #1B1130;
            font-size: 11px;
            font-weight: 900;
            padding: 6px 10px;
            border-radius: 999px;
            border: 2px solid #1B1130;
            box-shadow: 0 6px 14px rgba(0, 0, 0, 0.25);
            transform: rotate(6deg);
        }

        .km-car-arrow {
            position: absolute;
            top: 50%;
            transform: translateY(-50%);
            z-index: 5;
            width: 34px;
            height: 34px;
            border: none;
            border-radius: 50%;
            background: rgba(27, 17, 48, 0.72);
            color: #FFFFFF;
            font-size: 20px;
            line-height: 1;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            opacity: 0.9;
            transition: background-color 0.2s ease, opacity 0.2s ease;
        }

        .km-carousel:hover .km-car-arrow {
            opacity: 1;
        }

        .km-car-arrow:hover {
            background: var(--yellow);
            color: #1B1130;
        }

        .km-car-prev { left: 12px; }
        .km-car-next { right: 12px; }

        .km-car-dots {
            position: absolute;
            bottom: 12px;
            left: 50%;
            transform: translateX(-50%);
            z-index: 6;
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .km-car-dot {
            width: 8px;
            height: 8px;
            border-radius: 999px;
            border: none;
            padding: 0;
            background: rgba(255, 255, 255, 0.5);
            cursor: pointer;
            transition: width 0.22s ease, background-color 0.22s ease;
        }

        .km-car-dot.active {
            width: 24px;
            background: var(--yellow);
        }

        /* Side Mini Promo Cards (Shopee right-side banners) */
        .km-side-ads {
            display: flex;
            flex-direction: column;
            gap: 14px;
        }

        .km-mini-ad {
            position: relative;
            flex: 1;
            border-radius: 14px;
            padding: 18px 20px;
            color: #FFFFFF;
            text-decoration: none;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            overflow: hidden;
            border: 1px solid rgba(245, 197, 24, 0.35);
            box-shadow: 0 10px 22px rgba(27, 17, 48, 0.11);
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }

        .km-mini-ad:hover {
            transform: translateY(-2px);
            box-shadow: 0 14px 26px rgba(27, 17, 48, 0.18);
            color: #FFFFFF;
        }

        .km-mini-top {
            background: linear-gradient(135deg, #27134d 0%, #5b28a8 100%);
        }

        .km-mini-bot {
            background: linear-gradient(135deg, #1b1130 0%, #3a1f6e 100%);
        }

        .km-mini-tag {
            display: inline-block;
            align-self: flex-start;
            background: rgba(250, 204, 21, 0.2);
            color: var(--yellow);
            border: 1px solid rgba(250, 204, 21, 0.55);
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 0.7px;
            text-transform: uppercase;
            padding: 3px 9px;
            border-radius: 999px;
        }

        .km-mini-title {
            font-size: 18px;
            font-weight: 900;
            line-height: 1.2;
            margin: 8px 0 4px;
        }

        .km-mini-title span {
            color: var(--yellow);
        }

        .km-mini-sub {
            font-size: 12px;
            color: #E3D9F7;
            margin: 0;
        }

        /* =====================================================
           FEATURED PROMOS & INFO SECTIONS
        ===================================================== */
        .km-section {
            padding: 48px 0;
        }

        .km-section-soft {
            background-color: var(--bg-soft);
            border-top: 1px solid var(--border);
            border-bottom: 1px solid var(--border);
        }

        .km-sec-head {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: flex-end;
            gap: 16px;
            margin-bottom: 28px;
        }

        .km-sec-title {
            font-size: 26px;
            font-weight: 900;
            color: var(--purple-main);
            margin: 0 0 4px;
        }

        .km-sec-sub {
            font-size: 13.5px;
            color: var(--text-muted);
            margin: 0;
        }

        .km-search-input {
            min-width: 250px;
            padding: 10px 14px;
            border: 1.5px solid #D8CFE9;
            border-radius: 10px;
            font-size: 13.5px;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        .km-search-input:focus {
            outline: none;
            border-color: var(--purple-main);
            box-shadow: 0 0 0 3.5px rgba(250, 204, 21, 0.35);
        }

        .km-promo-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 22px;
        }

        .km-promo-card {
            background: var(--bg-white);
            border: 1px solid var(--border);
            border-radius: 16px;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            box-shadow: 0 10px 24px rgba(34, 23, 59, 0.06);
            transition: box-shadow 0.22s ease, border-color 0.22s ease;
        }

        .km-promo-card:hover {
            border-color: rgba(76, 36, 138, 0.35);
            box-shadow: 0 16px 32px rgba(76, 36, 138, 0.13);
        }

        .km-promo-img-wrap {
            width: 100%;
            aspect-ratio: 16 / 10;
            background-color: var(--purple-deep);
            overflow: hidden;
            border-bottom: 1px solid var(--border);
        }

        .km-promo-img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }

        .km-promo-body {
            padding: 20px 22px 0;
        }

        .km-badge {
            display: inline-block;
            background: #FFF8DB;
            color: var(--purple-dark);
            border: 1px solid var(--yellow-gold);
            font-size: 11.5px;
            font-weight: 800;
            padding: 4px 10px;
            border-radius: 999px;
            margin-bottom: 12px;
        }

        .km-merchant-name {
            font-size: 12px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: var(--text-muted);
            margin-bottom: 4px;
        }

        .km-promo-title {
            font-size: 18px;
            font-weight: 800;
            color: var(--purple-main);
            margin-bottom: 8px;
        }

        .km-promo-desc {
            font-size: 13.5px;
            line-height: 1.55;
            color: var(--text-muted);
            margin-bottom: 18px;
        }

        .km-promo-foot {
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-top: 1px solid var(--border);
            padding: 12px 22px 18px;
            margin-top: auto;
            font-size: 12px;
            font-weight: 700;
            color: var(--text-muted);
        }

        .km-promo-link {
            color: var(--purple-main);
            text-decoration: none;
            font-weight: 800;
        }

        .km-promo-link:hover {
            color: var(--purple-hover);
            text-decoration: underline;
        }

        .km-info-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 20px;
        }

        .km-info-box {
            background: var(--bg-white);
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 20px;
        }

        .km-info-box h3 {
            font-size: 16px;
            font-weight: 800;
            color: var(--purple-main);
            margin-bottom: 8px;
        }

        .km-info-box p {
            font-size: 13.5px;
            color: var(--text-muted);
            margin: 0;
            line-height: 1.55;
        }

        @media (max-width: 960px) {
            .km-ads-grid {
                grid-template-columns: 1fr;
            }
            .km-side-ads {
                flex-direction: row;
            }
            .km-promo-grid,
            .km-info-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 700px) {
            .km-ad-slide {
                grid-template-columns: 1fr;
                padding: 24px 44px 42px;
                min-height: 360px;
            }
            .km-ad-img {
                height: 150px;
            }
            .km-side-ads {
                flex-direction: column;
            }
        }
    </style>
</head>
<body class="km-page">

    <?php
    $headerFile = __DIR__ . '/includes/header.php';
    if (file_exists($headerFile)) {
        require_once $headerFile;
    }
    ?>

    <main class="km-main">

        <!-- SHOPEE-STYLE PROMO SLIDER ADS BANNER -->
        <section class="km-ads-wrap" aria-label="Featured KLICKCard Promotional Ads">
            <div class="container" style="max-width: 1120px;">
                <div class="km-ads-grid">

                    <!-- Left Main Auto-Sliding Carousel -->
                    <div class="km-carousel" id="kmAdCarousel">
                        <div class="km-carousel-track" id="kmAdTrack">

                            <!-- AD SLIDE 1: 10% OFF -->
                            <div class="km-ad-slide km-ad-1">
                                <div class="km-ad-copy">
                                    <span class="km-ad-pill">FLASH VOUCHER &bull; 10% OFF</span>
                                    <h1 class="km-ad-headline">
                                        GET <span>10% OFF</span><br>
                                        PARTNER STORES
                                    </h1>
                                    <p class="km-ad-desc">
                                        I-present ang iyong KLICKCard sa checkout para sa instant 10% member discount sa participating shops.
                                    </p>
                                    <div class="km-ad-btns">
                                        <a href="#merchants" class="km-ad-cta">View Promos &rarr;</a>
                                        <?php if (!$isLoggedIn): ?>
                                            <a href="auth/register.php" class="km-ad-cta-alt">Join</a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="km-ad-visual">
                                    <span class="km-ad-sticker">10% OFF</span>
                                    <img
                                        src="assets/img/card.jpg"
                                        alt="KLICKCard 10% Off Promo"
                                        class="km-ad-img"
                                        onerror="this.onerror=null;this.src='https://images.unsplash.com/photo-1607082349566-187342175e2f?auto=format&fit=crop&w=900&q=85';"
                                    >
                                </div>
                            </div>

                            <!-- AD SLIDE 2: 15% OFF FOOD & DRINKS -->
                            <div class="km-ad-slide km-ad-2">
                                <div class="km-ad-copy">
                                    <span class="km-ad-pill">CAFE &amp; DINING DEAL</span>
                                    <h2 class="km-ad-headline">
                                        SAVE <span>15% OFF</span><br>
                                        FOOD &amp; DRINKS
                                    </h2>
                                    <p class="km-ad-desc">
                                        Sulit ang kape at merienda sa mga partner cafes at restaurants gamit ang active KLICKCard mo.
                                    </p>
                                    <div class="km-ad-btns">
                                        <a href="#merchants" class="km-ad-cta">Explore Cafe Deals &rarr;</a>
                                    </div>
                                </div>
                                <div class="km-ad-visual">
                                    <span class="km-ad-sticker">15% OFF</span>
                                    <img
                                        src="https://images.unsplash.com/photo-1509042239860-f550ce710b93?auto=format&fit=crop&w=900&q=85"
                                        alt="Food and Drinks Promo"
                                        class="km-ad-img"
                                    >
                                </div>
                            </div>

                            <!-- AD SLIDE 3: ₱200 OFF LIFESTYLE -->
                            <div class="km-ad-slide km-ad-3">
                                <div class="km-ad-copy">
                                    <span class="km-ad-pill">SHOPPING REWARDS</span>
                                    <h2 class="km-ad-headline">
                                        ENJOY <span>₱200 OFF</span><br>
                                        MEMBER PERKS
                                    </h2>
                                    <p class="km-ad-desc">
                                        Mas malaking tipid sa apparel, essentials, at lifestyle purchases para sa verified members.
                                    </p>
                                    <div class="km-ad-btns">
                                        <a href="#merchants" class="km-ad-cta">See Lifestyle Ads &rarr;</a>
                                    </div>
                                </div>
                                <div class="km-ad-visual">
                                    <span class="km-ad-sticker">₱200 OFF</span>
                                    <img
                                        src="https://images.unsplash.com/photo-1441986300917-64674bd600d8?auto=format&fit=crop&w=900&q=85"
                                        alt="Lifestyle Shopping Promo"
                                        class="km-ad-img"
                                    >
                                </div>
                            </div>

                            <!-- AD SLIDE 4: CASHBACK & REWARDS -->
                            <div class="km-ad-slide km-ad-4">
                                <div class="km-ad-copy">
                                    <span class="km-ad-pill">WEEKLY REWARDS AD</span>
                                    <h2 class="km-ad-headline">
                                        EARN <span>5% CASHBACK</span><br>
                                        EVERYDAY
                                    </h2>
                                    <p class="km-ad-desc">
                                        Abangan ang mga bagong merchant promos, voucher drops, at seasonal deals sa partner shops.
                                    </p>
                                    <div class="km-ad-btns">
                                        <a href="#merchants" class="km-ad-cta">Browse All Ads &rarr;</a>
                                    </div>
                                </div>
                                <div class="km-ad-visual">
                                    <span class="km-ad-sticker">5% BACK</span>
                                    <img
                                        src="https://images.unsplash.com/photo-1556742049-0cfed4f6a45d?auto=format&fit=crop&w=900&q=85"
                                        alt="KLICKCard Rewards Ad"
                                        class="km-ad-img"
                                    >
                                </div>
                            </div>

                        </div>

                        <button type="button" class="km-car-arrow km-car-prev" id="kmAdPrev" aria-label="Previous promo">&lsaquo;</button>
                        <button type="button" class="km-car-arrow km-car-next" id="kmAdNext" aria-label="Next promo">&rsaquo;</button>
                        <div class="km-car-dots" id="kmAdDots"></div>
                    </div>

                    <!-- Right Stacked Promo Ads (Shopee style) -->
                    <div class="km-side-ads">
                        <a href="#merchants" class="km-mini-ad km-mini-top">
                            <span class="km-mini-tag">Featured Ad</span>
                            <div>
                                <div class="km-mini-title">Up to <span>15% OFF</span> Dining</div>
                                <p class="km-mini-sub">Partner cafes, drinks, at snacks deals ngayon.</p>
                            </div>
                        </a>

                        <a href="#merchants" class="km-mini-ad km-mini-bot">
                            <span class="km-mini-tag">Hot Offer</span>
                            <div>
                                <div class="km-mini-title"><span>₱200 OFF</span> &amp; Cashback</div>
                                <p class="km-mini-sub">Mga piling retail at lifestyle promos sa baba.</p>
                            </div>
                        </a>
                    </div>

                </div>
            </div>
        </section>

        <!-- FEATURED MERCHANT PROMOS -->
        <section id="merchants" class="km-section">
            <div class="container" style="max-width: 1120px;">
                <div class="km-sec-head">
                    <div>
                        <h2 class="km-sec-title">Featured Merchant Promos</h2>
                        <p class="km-sec-sub">Piling offers at ads mula sa mga partner merchants.</p>
                    </div>
                    <input type="search" id="promoSearch" class="km-search-input" placeholder="Search merchant or promo...">
                </div>

                <div class="km-promo-grid" id="promoGrid">
                    <?php foreach ($promos as $promo): ?>
                        <?php
                        $promoImg = trim((string) ($promo['image'] ?? ''));
                        if ($promoImg === '') {
                            $promoImg = 'assets/img/card.jpg';
                        }
                        ?>
                        <article class="km-promo-card" data-search="<?= htmlspecialchars(strtolower($promo['merchant'] . ' ' . $promo['category'] . ' ' . $promo['title'] . ' ' . $promo['description'])) ?>">
                            <div>
                                <div class="km-promo-img-wrap">
                                    <img
                                        src="<?= htmlspecialchars($promoImg) ?>"
                                        alt="<?= htmlspecialchars($promo['title']) ?>"
                                        class="km-promo-img"
                                        onerror="this.onerror=null;this.src='assets/img/card.jpg';"
                                    >
                                </div>
                                <div class="km-promo-body">
                                    <span class="km-badge"><?= htmlspecialchars($promo['badge']) ?></span>
                                    <div class="km-merchant-name"><?= htmlspecialchars($promo['merchant']) ?> &bull; <?= htmlspecialchars($promo['category']) ?></div>
                                    <h3 class="km-promo-title"><?= htmlspecialchars($promo['title']) ?></h3>
                                    <p class="km-promo-desc"><?= htmlspecialchars($promo['description']) ?></p>
                                </div>
                            </div>
                            <div class="km-promo-foot">
                                <span>Valid: <?= htmlspecialchars($promo['valid_until']) ?></span>
                                <a href="#merchants" class="km-promo-link">Promo Details &rarr;</a>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>

        <section id="download" class="km-section km-section-soft">
            <div class="container" style="max-width: 1120px;">
                <div class="km-info-grid">
                    <div class="km-info-box">
                        <h3>1. Browse Active Ads</h3>
                        <p>Tingnan ang mga featured discounts, cashback ads, at seasonal deals sa carousel at promo grid.</p>
                    </div>
                    <div id="faqs" class="km-info-box">
                        <h3>2. Filter Partner Stores</h3>
                        <p>Gamitin ang search box sa itaas para mahanap agad ang merchant o promo na kailangan mo.</p>
                    </div>
                    <div id="contact" class="km-info-box">
                        <h3>3. Present at Checkout</h3>
                        <p>Ipakita ang iyong KLICKCard sa partner merchants para ma-avail ang naka-post na promo.</p>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <?php
    $footerFile = __DIR__ . '/includes/footer.php';
    if (file_exists($footerFile)) {
        require_once $footerFile;
    }
    ?>

    <script>
        // Shopee-style Auto-Sliding Promo Carousel
        (function () {
            const carousel = document.getElementById('kmAdCarousel');
            const track = document.getElementById('kmAdTrack');
            const dotsWrap = document.getElementById('kmAdDots');
            const prevBtn = document.getElementById('kmAdPrev');
            const nextBtn = document.getElementById('kmAdNext');

            if (carousel && track) {
                const slides = Array.from(track.children);
                const total = slides.length;
                let index = 0;
                let timer = null;

                function renderDots() {
                    if (!dotsWrap) return;
                    dotsWrap.innerHTML = '';
                    slides.forEach((_, idx) => {
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = 'km-car-dot' + (idx === index ? ' active' : '');
                        btn.setAttribute('aria-label', 'Go to slide ' + (idx + 1));
                        btn.addEventListener('click', () => {
                            goTo(idx);
                            restartAuto();
                        });
                        dotsWrap.appendChild(btn);
                    });
                }

                function goTo(nextIdx) {
                    if (total === 0) return;
                    index = ((nextIdx % total) + total) % total;
                    track.style.transform = 'translateX(-' + (index * 100) + '%)';
                    if (dotsWrap) {
                        Array.from(dotsWrap.children).forEach((dot, idx) => {
                            dot.classList.toggle('active', idx === index);
                        });
                    }
                }

                function startAuto() {
                    stopAuto();
                    if (total > 1) {
                        timer = setInterval(() => goTo(index + 1), 4500);
                    }
                }

                function stopAuto() {
                    if (timer) {
                        clearInterval(timer);
                        timer = null;
                    }
                }

                function restartAuto() {
                    startAuto();
                }

                prevBtn?.addEventListener('click', () => {
                    goTo(index - 1);
                    restartAuto();
                });

                nextBtn?.addEventListener('click', () => {
                    goTo(index + 1);
                    restartAuto();
                });

                carousel.addEventListener('mouseenter', stopAuto);
                carousel.addEventListener('mouseleave', startAuto);

                renderDots();
                goTo(0);
                startAuto();
            }

            // Live search filter for Featured Merchant Promos
            const searchInput = document.getElementById('promoSearch');
            const cards = Array.from(document.querySelectorAll('#promoGrid .km-promo-card'));

            searchInput?.addEventListener('input', () => {
                const q = (searchInput.value || '').trim().toLowerCase();
                cards.forEach((card) => {
                    const hay = card.getAttribute('data-search') || '';
                    card.style.display = (q === '' || hay.includes(q)) ? '' : 'none';
                });
            });
        })();
    </script>
</body>
</html>
<?php
if (ob_get_level() > 0) {
    ob_end_flush();
}