<?php
/**
 * Forafa-App — Backend API Entry Point (PHP Native + MySQL)
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');

require_once __DIR__ . '/config/config.php';

// Sentry error logging (Tugas 7): aktif hanya bila SENTRY_DSN diisi di .env /
// variabel lingkungan hosting. DSN tidak pernah ditulis di kode.
$sentryAutoload = __DIR__ . '/../vendor/autoload.php';
if (file_exists($sentryAutoload)) {
    require_once $sentryAutoload;
}
$sentryDsn = env('SENTRY_DSN', '');
if (is_string($sentryDsn) && $sentryDsn !== '' && class_exists(\Sentry\SentrySdk::class)) {
    \Sentry\init([
        'dsn' => $sentryDsn,
        'environment' => (string) env('SENTRY_ENVIRONMENT', env('APP_ENV', 'development')),
        'traces_sample_rate' => (float) env('SENTRY_TRACES_SAMPLE_RATE', '0.0'),
        'send_default_pii' => false,
    ]);
}
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/models/Session.php';
require_once __DIR__ . '/models/User.php';
require_once __DIR__ . '/models/VotingQuestion.php';
require_once __DIR__ . '/models/GoogleAuth.php';
if (file_exists(__DIR__ . '/models/OTP.php')) {
    require_once __DIR__ . '/models/OTP.php';
}
require_once __DIR__ . '/models/Participant.php';
require_once __DIR__ . '/models/IdentityResolver.php';
require_once __DIR__ . '/models/IdentityReview.php';
require_once __DIR__ . '/models/Notification.php';
require_once __DIR__ . '/models/Recommendation.php';
require_once __DIR__ . '/models/WarningSystem.php';
require_once __DIR__ . '/routes/Router.php';
require_once __DIR__ . '/middlewares/CorsMiddleware.php';
require_once __DIR__ . '/middlewares/AuthMiddleware.php';
require_once __DIR__ . '/middlewares/RateLimitMiddleware.php';
require_once __DIR__ . '/middlewares/SpamProtectionMiddleware.php';
require_once __DIR__ . '/middlewares/InputPolicyMiddleware.php';
require_once __DIR__ . '/controllers/AuthController.php';
require_once __DIR__ . '/controllers/EmailOtpController.php';
require_once __DIR__ . '/controllers/UserController.php';
require_once __DIR__ . '/controllers/InteractionController.php';
require_once __DIR__ . '/controllers/QuestionController.php';
require_once __DIR__ . '/controllers/ResponseController.php';
require_once __DIR__ . '/controllers/PublicController.php';
require_once __DIR__ . '/controllers/IdentityReviewController.php';
require_once __DIR__ . '/controllers/NotificationController.php';
require_once __DIR__ . '/controllers/RecommendationController.php';
require_once __DIR__ . '/controllers/WarningController.php';
require_once __DIR__ . '/controllers/AnalyticsController.php';
require_once __DIR__ . '/controllers/MediaController.php';
require_once __DIR__ . '/controllers/IdentityReviewController.php';
require_once __DIR__ . '/routes/api.php';

// 1. Handle CORS (including preflight OPTIONS)
CorsMiddleware::handle();

// 2. Initialize Router & Register routes
$router = new Router();
registerApiRoutes($router);

// 3. Dispatch incoming request
$router->dispatch();
