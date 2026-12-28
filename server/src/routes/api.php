<?php
/**
 * Route Definitions for Forafa-App
 */

declare(strict_types=1);

function registerApiRoutes(Router $router): void {
    // Health Check & Root
    $healthCheck = function() {
        // SHA commit yang sedang berjalan, supaya health check membuktikan
        // versi yang terdeploy — bukan sekadar "status ok" dari versi lama.
        // Vercel mengisi VERCEL_GIT_COMMIT_SHA otomatis; platform lain bisa
        // mengisi APP_COMMIT_SHA. Kosong bila tidak diketahui (lokal).
        $commitSha = getenv('APP_COMMIT_SHA') ?: getenv('VERCEL_GIT_COMMIT_SHA') ?: '';
        ApiResponse::json([
            'status' => 'ok',
            'service' => 'Forafa-App Backend API',
            'technology' => 'PHP Native + MySQL',
            'version' => '1.0.0',
            'commit' => $commitSha !== '' ? substr($commitSha, 0, 7) : null,
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
        ], 200);
    };

    $router->get('/', $healthCheck);
    $router->get('/health', $healthCheck);
    $router->get('/api/v1', $healthCheck);

    // Register routes for both '/api/v1' prefix and direct path for compatibility
    $prefixes = ['/api/v1', ''];

    foreach ($prefixes as $p) {
        // --------------------------------------------------------------------------
        // Auth & Session Routes
        // --------------------------------------------------------------------------
        $router->post("{$p}/auth/register", [AuthController::class, 'register']);
        $router->post("{$p}/auth/login", [AuthController::class, 'login']);
        // Login akun Google: tukar ID token GIS dengan JWT backend — dipakai
        // supaya kiriman saat login (submit publik) tercatat user_id-nya dan
        // tampil di GET /responses/mine dari perangkat mana pun.
        $router->post("{$p}/auth/google", [AuthController::class, 'googleLogin']);
        $router->post("{$p}/auth/logout", [AuthController::class, 'logout']);
        // Verifikasi email pendaftaran — kode 5 digit dari forafagroup@gmail.com.
        $router->post("{$p}/auth/email-otp/send", [EmailOtpController::class, 'send']);
        $router->post("{$p}/auth/email-otp/verify", [EmailOtpController::class, 'verify']);
        $router->get("{$p}/auth/me", [AuthController::class, 'me']);
        $router->get("{$p}/auth/session", [AuthController::class, 'validateSession']);
        $router->get("{$p}/auth/validate-session", [AuthController::class, 'validateSession']);

        // --------------------------------------------------------------------------
        // Users Management Routes (Admin & Profile)
        // --------------------------------------------------------------------------
        $router->get("{$p}/users", [UserController::class, 'list']);
        $router->post("{$p}/users", [UserController::class, 'create']);
        $router->get("{$p}/users/{id}", [UserController::class, 'getDetail']);
        $router->patch("{$p}/users/{id}", [UserController::class, 'update']);
        $router->delete("{$p}/users/{id}", [UserController::class, 'delete']);

        // --------------------------------------------------------------------------
        // Interactions Routes (Voting, Feedback, Anon)
        // --------------------------------------------------------------------------
        $router->get("{$p}/interactions", [InteractionController::class, 'list']);
        $router->post("{$p}/interactions", [InteractionController::class, 'create']);
        $router->get("{$p}/interactions/{id}", [InteractionController::class, 'getDetail']);
        $router->patch("{$p}/interactions/{id}", [InteractionController::class, 'update']);
        $router->delete("{$p}/interactions/{id}", [InteractionController::class, 'delete']);
        $router->get("{$p}/interactions/{id}/responses", [InteractionController::class, 'getResponses']);

        // --------------------------------------------------------------------------
        // Voting Questions & Branching Routes
        // --------------------------------------------------------------------------
        $router->get("{$p}/interactions/{id}/questions", [QuestionController::class, 'list']);
        $router->post("{$p}/interactions/{id}/questions", [QuestionController::class, 'create']);
        $router->post("{$p}/interactions/{id}/questions/reorder", [QuestionController::class, 'reorder']);

        // --------------------------------------------------------------------------
        // Recommendation Rules & Results Routes (IF-ELSE Voting Recommendation)
        // --------------------------------------------------------------------------
        $router->get("{$p}/interactions/{id}/recommendation/rules", [RecommendationController::class, 'listRules']);
        $router->post("{$p}/interactions/{id}/recommendation/rules", [RecommendationController::class, 'createRule']);
        $router->patch("{$p}/interactions/{id}/recommendation/rules/{rid}", [RecommendationController::class, 'updateRule']);
        $router->delete("{$p}/interactions/{id}/recommendation/rules/{rid}", [RecommendationController::class, 'deleteRule']);
        $router->get("{$p}/interactions/{id}/recommendation/results", [RecommendationController::class, 'listResults']);
        $router->get("{$p}/interactions/{id}/questions/{qid}", [QuestionController::class, 'getDetail']);
        $router->patch("{$p}/interactions/{id}/questions/{qid}", [QuestionController::class, 'update']);
        $router->delete("{$p}/interactions/{id}/questions/{qid}", [QuestionController::class, 'delete']);

        // --------------------------------------------------------------------------
        // Responses Management Routes
        // --------------------------------------------------------------------------
        $router->get("{$p}/responses/export/csv", [ResponseController::class, 'exportCsv']);
        $router->get("{$p}/responses/mine", [ResponseController::class, 'mine']);
        $router->get("{$p}/responses", [ResponseController::class, 'list']);
        $router->patch("{$p}/responses/{id}", [ResponseController::class, 'update']);
        $router->delete("{$p}/responses/{id}", [ResponseController::class, 'delete']);

        // --------------------------------------------------------------------------
        // Public Portal Routes (No Auth)
        // --------------------------------------------------------------------------
        $router->get("{$p}/public/{slug}", [PublicController::class, 'getDetail']);
        $router->post("{$p}/public/{slug}/submit", [PublicController::class, 'submit']);

        // --------------------------------------------------------------------------
        // Manual Identity Review Routes (Twin / Ambiguous Identity Inspection)
        // --------------------------------------------------------------------------
        $router->get("{$p}/identity-reviews", [IdentityReviewController::class, 'list']);
        $router->get("{$p}/interactions/{id}/identity-reviews", [IdentityReviewController::class, 'list']);
        $router->get("{$p}/identity-reviews/{id}", [IdentityReviewController::class, 'getDetail']);
        $router->patch("{$p}/identity-reviews/{id}/resolve", [IdentityReviewController::class, 'resolve']);
        $router->post("{$p}/identity-reviews/{id}/resolve", [IdentityReviewController::class, 'resolve']);

        // --------------------------------------------------------------------------
        // Notifications Routes (Private per User)
        // --------------------------------------------------------------------------
        $router->get("{$p}/notifications", [NotificationController::class, 'list']);
        $router->get("{$p}/notifications/unread-count", [NotificationController::class, 'unreadCount']);
        $router->post("{$p}/notifications/read-all", [NotificationController::class, 'markAllRead']);
        $router->post("{$p}/notifications/{id}/read", [NotificationController::class, 'markRead']);

        // --------------------------------------------------------------------------
        // Media Routes (Cloudinary signed upload & destroy, Tugas 5)
        // --------------------------------------------------------------------------
        $router->post("{$p}/media/sign", [MediaController::class, 'signUpload']);
        $router->delete("{$p}/media", [MediaController::class, 'destroy']);

        // --------------------------------------------------------------------------
        // Analytics & Overview Routes
        // --------------------------------------------------------------------------
        $router->get("{$p}/analytics/overview", [AnalyticsController::class, 'overview']);
        $router->get("{$p}/analytics/user-stats", [AnalyticsController::class, 'userStats']);

        // --------------------------------------------------------------------------
        // User Warning & Consequence System Routes
        // --------------------------------------------------------------------------
        $router->get("{$p}/warnings/me", [WarningController::class, 'myWarnings']);
        $router->get("{$p}/warnings/users/{id}", [WarningController::class, 'userSummary']);
        $router->get("{$p}/warnings", [WarningController::class, 'list']);
        $router->post("{$p}/warnings", [WarningController::class, 'issue']);
        $router->patch("{$p}/warnings/{id}/resolve", [WarningController::class, 'resolve']);
        $router->post("{$p}/warnings/{id}/resolve", [WarningController::class, 'resolve']);

        // --------------------------------------------------------------------------
        // Platform Policy & AI Prohibition Audit Routes
        // --------------------------------------------------------------------------
        $router->get("{$p}/policy", function() {
            $config = require __DIR__ . '/../config/config.php';
            $db = Database::getConnection();
            InputPolicyMiddleware::ensureTablesExist($db);
            $rows = $db->query("SELECT policy_key, policy_value, description FROM platform_policies")->fetchAll(PDO::FETCH_ASSOC);
            ApiResponse::json([
                'allow_ai_integration' => false,
                'server_validation_enforced' => true,
                'input_limits' => $config['input_validation'] ?? [],
                'database_policies' => $rows,
            ], 200);
        });

        $router->get("{$p}/policy/violations", function() {
            AuthMiddleware::requireAdmin();
            $db = Database::getConnection();
            InputPolicyMiddleware::ensureTablesExist($db);
            $limit = max(1, min(200, (int)($_GET['limit'] ?? 50)));
            $stmt = $db->prepare("SELECT * FROM policy_violations ORDER BY created_at DESC LIMIT :limit");
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
            ApiResponse::json($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], 200);
        });
    }
}
