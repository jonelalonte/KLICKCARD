<?php
// includes/footer.php
$footerScriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
$footerScriptDir = str_replace('\\', '/', dirname($footerScriptName));
$footerInSubfolder = preg_match('#/(auth|customer|admin|agent)$#', $footerScriptDir) === 1;
$footerBasePath = $footerInSubfolder ? '..' : '.';

$footerLogoPath = $footerBasePath . '/assets/img/logo.png';
$footerHomeUrl = $footerBasePath . '/index.php';
$footerLoginUrl = $footerInSubfolder ? 'login.php' : 'auth/login.php';
$footerRegisterUrl = $footerInSubfolder ? 'register.php' : 'auth/register.php';
$footerProfileUrl = $footerBasePath . '/customer/profile.php';
?>
<style>
    .km-footer {
        background: linear-gradient(180deg, #1B0F31 0%, #140B24 100%);
        color: #A99EC2;
        border-top: 1px solid rgba(245, 197, 24, 0.14);
        margin-top: auto;
        font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
        overflow-x: hidden;
    }

    .km-footer-top {
        padding: 52px 0 38px;
    }

    .km-footer-grid {
        display: grid;
        grid-template-columns: 1.45fr 1fr 1fr 1.15fr;
        gap: 36px;
        align-items: start;
    }

    .km-footer-brand {
        display: inline-flex;
        align-items: center;
        gap: 10px;
        text-decoration: none;
        margin-bottom: 14px;
        transition: transform 0.22s ease;
    }

    .km-footer-brand:hover {
        transform: translateY(-1px);
    }

    .km-footer-logo {
        height: 28px;
        width: auto;
        max-width: 36px;
        object-fit: contain;
        filter: drop-shadow(0 4px 10px rgba(245, 197, 24, 0.2));
    }

    .km-footer-brand-text {
        font-size: 21px;
        font-weight: 900;
        letter-spacing: 0.2px;
        color: #FFFFFF;
        line-height: 1;
    }

    .km-footer-brand-text span {
        color: #F5C518;
    }

    .km-footer-desc {
        font-size: 13.5px;
        line-height: 1.65;
        color: #9A8EB5;
        max-width: 290px;
        margin: 0 0 20px;
    }

    .km-footer-socials {
        display: flex;
        align-items: center;
        gap: 10px;
    }

    .km-social-btn {
        width: 36px;
        height: 36px;
        border-radius: 50%;
        background-color: #281B45;
        border: 1px solid rgba(255, 255, 255, 0.08);
        color: #C7BBE0;
        font-size: 11px;
        font-weight: 800;
        letter-spacing: 0.4px;
        text-decoration: none;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        transition: background-color 0.2s ease, color 0.2s ease, border-color 0.2s ease, transform 0.2s ease;
    }

    .km-social-btn:hover {
        background-color: #F5C518;
        border-color: #F5C518;
        color: #190D2E;
        transform: translateY(-2px);
    }

    .km-footer-heading {
        font-size: 11.5px;
        font-weight: 800;
        letter-spacing: 1px;
        text-transform: uppercase;
        color: #FFFFFF;
        margin-bottom: 16px;
    }

    .km-footer-links {
        list-style: none;
        padding: 0;
        margin: 0;
        display: flex;
        flex-direction: column;
        gap: 11px;
    }

    .km-footer-links a {
        position: relative;
        display: inline-block;
        color: #9A8EB5;
        font-size: 13.5px;
        text-decoration: none;
        transition: color 0.2s ease, transform 0.2s ease;
    }

    .km-footer-links a:hover {
        color: #FFFFFF;
        transform: translateX(3px);
    }

    .km-footer-contact {
        list-style: none;
        padding: 0;
        margin: 0;
        display: flex;
        flex-direction: column;
        gap: 11px;
        font-size: 13.5px;
        color: #9A8EB5;
    }

    .km-footer-contact a {
        color: #9A8EB5;
        text-decoration: none;
        transition: color 0.2s ease;
    }

    .km-footer-contact a:hover {
        color: #F5C518;
    }

    .km-footer-bottom {
        border-top: 1px solid rgba(255, 255, 255, 0.08);
        padding: 18px 0 22px;
    }

    .km-footer-bottom-inner {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        font-size: 12.5px;
        color: #7D7199;
    }

    .km-footer-legal {
        display: flex;
        align-items: center;
        gap: 20px;
    }

    .km-footer-legal a {
        color: #7D7199;
        text-decoration: none;
        transition: color 0.2s ease;
    }

    .km-footer-legal a:hover {
        color: #F5C518;
    }

    @media (max-width: 900px) {
        .km-footer-grid {
            grid-template-columns: 1fr 1fr;
            gap: 28px;
        }
    }

    @media (max-width: 576px) {
        .km-footer-top {
            padding: 40px 0 28px;
        }

        .km-footer-grid {
            grid-template-columns: 1fr;
            gap: 24px;
        }

        .km-footer-bottom-inner {
            flex-direction: column;
            text-align: center;
            gap: 10px;
        }
    }
</style>

<footer class="km-footer">
    <div class="km-footer-top">
        <div class="container" style="max-width: 1120px;">
            <div class="km-footer-grid">
                <div>
                    <a href="<?= htmlspecialchars($footerHomeUrl) ?>" class="km-footer-brand">
                        <img src="<?= htmlspecialchars($footerLogoPath) ?>" alt="KLICKCard Logo" class="km-footer-logo">
                        <span class="km-footer-brand-text">KLICK<span>Card</span></span>
                    </a>
                    <p class="km-footer-desc">
                        One card. Unlimited possibilities. Your everyday cashback and discount companion, everywhere you shop.
                    </p>
                    <div class="km-footer-socials" aria-label="Social Media Links">
                        <a href="#facebook" class="km-social-btn" aria-label="Facebook" title="Facebook">F</a>
                        <a href="#instagram" class="km-social-btn" aria-label="Instagram" title="Instagram">IG</a>
                        <a href="#tiktok" class="km-social-btn" aria-label="TikTok" title="TikTok">TT</a>
                    </div>
                </div>

                <div>
                    <div class="km-footer-heading">Explore</div>
                    <ul class="km-footer-links">
                        <li><a href="<?= htmlspecialchars($footerHomeUrl) ?>">Home</a></li>
                        <li><a href="<?= htmlspecialchars($footerHomeUrl) ?>#merchants">For Merchants</a></li>
                        <li><a href="<?= htmlspecialchars($footerHomeUrl) ?>#download">Download the App</a></li>
                        <li><a href="<?= htmlspecialchars($footerHomeUrl) ?>#contact">Contact Us</a></li>
                    </ul>
                </div>

                <div>
                    <div class="km-footer-heading">Membership</div>
                    <ul class="km-footer-links">
                        <li><a href="<?= htmlspecialchars($footerRegisterUrl) ?>">Join for &#8369;299</a></li>
                        <li><a href="<?= htmlspecialchars($footerProfileUrl) ?>">Member Benefits</a></li>
                        <li><a href="<?= htmlspecialchars($footerLoginUrl) ?>">Member Login</a></li>
                        <li><a href="<?= htmlspecialchars($footerHomeUrl) ?>#faqs">FAQs</a></li>
                    </ul>
                </div>

                <div>
                    <div class="km-footer-heading">Get in Touch</div>
                    <ul class="km-footer-contact">
                        <li><a href="mailto:hello@klickcard.ph">hello@klickcard.ph</a></li>
                        <li><a href="tel:+639171234567">+63 917 123 4567</a></li>
                        <li>Mon–Sat, 9AM–6PM PHT</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>

    <div class="km-footer-bottom">
        <div class="container" style="max-width: 1120px;">
            <div class="km-footer-bottom-inner">
                <div>&copy; 2026 KlickCard. All rights reserved.</div>
                <div class="km-footer-legal">
                    <a href="#privacy">Privacy Policy</a>
                    <a href="#terms">Terms of Use</a>
                </div>
            </div>
        </div>
    </div>
</footer>