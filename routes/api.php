<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// --- 1. Import User/Public Controllers ---
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\ArticleController;
use App\Http\Controllers\Api\RegistrationController;
use App\Http\Controllers\Api\AdvertisementController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\LeaderboardController;
use App\Http\Controllers\Api\NotificationController; 
use App\Http\Controllers\Api\GlobalSearchController; 
use App\Http\Controllers\Api\EProductController;
use App\Http\Controllers\Api\MyEventController;
use App\Http\Controllers\Api\CourseController;

// --- 2. Import Checkout & Cart Controllers ---
use App\Http\Controllers\Api\EProductCheckoutController;
use App\Http\Controllers\Api\LessonCommentController;
use App\Http\Controllers\Api\CartController; // 🔥 IMPORT CART CONTROLLER 🔥
use App\Http\Controllers\Api\VideoStreamController;

// --- 3. Import Admin Controllers ---
use App\Http\Controllers\Api\Admin\EventController as AdminEvent;
use App\Http\Controllers\Api\Admin\RegistrationController as AdminReg;
use App\Http\Controllers\Api\Admin\AdvertisementController as AdminAd;
use App\Http\Controllers\Api\Admin\ArticleCategoryController as AdminCategory;
use App\Http\Controllers\Api\Admin\ArticleController as AdminArticle;
use App\Http\Controllers\Api\Admin\MaterialController as AdminMaterial;
use App\Http\Controllers\Api\Admin\SpeakerController as AdminSpeaker;
use App\Http\Controllers\Api\Admin\DashboardController as AdminDashboard;
use App\Http\Controllers\Api\Admin\UserController as AdminUser;
use App\Http\Controllers\Api\Admin\TransactionController as AdminTransaction;
use App\Http\Controllers\Api\Admin\TicketController as AdminTicket;
use App\Http\Controllers\Api\Admin\ReportController as AdminReport;
use App\Http\Controllers\Api\Admin\GlobalSearchController as AdminGlobalSearch;
use App\Http\Controllers\Api\Admin\NotificationController as AdminNotification;
use App\Http\Controllers\Api\Admin\EProductController as AdminEProduct;
use App\Http\Controllers\Api\Admin\EProductCategoryController as AdminEProductCategory;
use App\Http\Controllers\Api\Admin\ImageUploadController;
use App\Http\Controllers\Api\Admin\EProductTransactionController as AdminEProductTransaction;
use App\Http\Controllers\Api\Admin\EProductMaterialController as AdminEProductMaterial;
use App\Http\Controllers\Api\Admin\CourseCategoryController as AdminCourseCategory;
use App\Http\Controllers\Api\Admin\WithdrawalController;
use App\Http\Controllers\Api\Admin\CourseController as AdminCourse;
use App\Http\Controllers\Api\Admin\CourseTransactionController as AdminCourseTransaction;
use App\Http\Controllers\Api\Admin\CourseSectionController as AdminCourseSection;
use App\Http\Controllers\Api\Admin\CourseLessonController as AdminCourseLesson;
use App\Http\Controllers\Api\VoucherController;
use App\Http\Controllers\Api\Admin\VoucherController as AdminVoucherController;

/*
|--------------------------------------------------------------------------
| API Routes - Amania Institute Professional
|--------------------------------------------------------------------------
*/

// =========================================================================
// SECTION 1: PUBLIC ROUTES (Dapat diakses tanpa Login)
// =========================================================================
Route::get('/login', function () {
    return response()->json(['success' => false, 'message' => 'Unauthenticated. Silakan login terlebih dahulu.'], 401);
})->name('login');

Route::post('/login', [AuthController::class, 'login']);
Route::post('/register', [AuthController::class, 'register']);
Route::post('/auth/google', [AuthController::class, 'googleLogin']);
Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
Route::post('/reset-password', [AuthController::class, 'resetPassword']);

Route::get('/events', [EventController::class, 'index']);
Route::get('/events/{slug}', [EventController::class, 'show']);
Route::get('/articles', [ArticleController::class, 'index']);
Route::get('/articles/{slug}', [ArticleController::class, 'show']);
Route::get('/leaderboard', [LeaderboardController::class, 'index']);
Route::get('/advertisements', [AdvertisementController::class, 'index']);
Route::get('/global-search', [GlobalSearchController::class, 'search']);
// Rekomendasi (Apriori + kemiripan konten + popularitas) & pengingat kursus
Route::get('/recommendations', [\App\Http\Controllers\Api\RecommendationController::class, 'forItem'])->middleware('throttle:120,1');
Route::get('/trending', [\App\Http\Controllers\Api\RecommendationController::class, 'trending'])->middleware('throttle:120,1');
Route::get('/reminders/unsubscribe/{user}', [\App\Http\Controllers\Api\CourseReminderController::class, 'unsubscribe'])
    ->whereNumber('user')->middleware('signed')->name('reminders.unsubscribe');
Route::get('/vouchers/available', [VoucherController::class, 'available']);
Route::post('/vouchers/validate', [VoucherController::class, 'validate']);

Route::get('/e-products', [EProductController::class, 'index']);
Route::get('/e-products/{slug}', [EProductController::class, 'show']);

Route::get('/e-product-categories', [AdminEProductCategory::class, 'index']);

Route::get('/courses', [CourseController::class, 'index']);
Route::get('/courses/{slug}', [CourseController::class, 'show']);
Route::get('/courses/{slug}/reviews', [CourseController::class, 'getReviews']);
Route::get('/course-categories', [AdminCourseCategory::class, 'index']);

// 🔥 AI COURSE ADVISOR 🔥
Route::post('/ai/course-advisor', [CourseController::class, 'askCourseAdvisor']);

// 🤖 AI EVENT ASSISTANT (Hybrid RAG + Transactional Data) 🤖
// Bisa diakses tanpa login (public) tapi fitur cek tiket user hanya aktif jika auth tersedia
// Throttle 'ai-chat': batas request/menit per IP, bisa diatur admin (lihat AppServiceProvider)
Route::post('/ai/event-assistant', [\App\Http\Controllers\Api\EventAssistantController::class, 'chat'])
    ->middleware('throttle:ai-chat');
// Konfigurasi publik chatbot (aktif/nonaktif, nama bot, sapaan) — dibaca widget di frontend
Route::get('/ai/config', [\App\Http\Controllers\Api\EventAssistantController::class, 'publicConfig'])
    ->middleware('throttle:60,1');
// Feedback 👍/👎 per jawaban chatbot (dikaitkan ke log lewat message_id acak)
Route::post('/ai/event-assistant/feedback', [\App\Http\Controllers\Api\EventAssistantController::class, 'feedback'])
    ->middleware('throttle:30,1');


// Download file lesson & certificate — diluar auth:sanctum karena browser <a target="_blank"> tidak kirim Authorization header
// Auth ditangani di controller via ?token= query parameter
Route::get('/courses/lessons/{lessonId}/download', [CourseController::class, 'downloadLessonFile']);
Route::get('/my-courses/{slug}/certificate', [CourseController::class, 'downloadCertificate']);

// Verifikasi keaslian sertifikat (publik, dipakai QR di sertifikat)
Route::get('/certificates/verify/{code}', [\App\Http\Controllers\Api\CertificateController::class, 'verify'])->middleware('throttle:30,1');

// Pratinjau gratis e-book (halaman 1–10)
Route::get('/e-products/{slug}/preview', [EProductController::class, 'previewInfo'])->middleware('throttle:60,1');
Route::get('/e-products/{slug}/preview.pdf', [EProductController::class, 'previewFile'])->middleware('throttle:60,1');

// 🚀 Direct Download E-Product Material via Signed URL (Tanpa Auth Header)
Route::get('/e-product-materials/{id}/direct-download', [EProductController::class, 'directDownload']);

Route::post('/tripay/callback', [EProductCheckoutController::class, 'tripayWebhook']);

// 🔥 PROTECTED VIDEO STREAMING (Signed URL, tanpa auth header)
Route::get('/video/stream', [VideoStreamController::class, 'stream'])->name('video.stream');

// =========================================================================
// SECTION 2: MEMBER ROUTES (Wajib Login)
// =========================================================================
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', function (Request $request) {
        return response()->json(['success' => true, 'data' => $request->user()]);
    });
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/profile/update', [ProfileController::class, 'update']);
    
    Route::post('/register-event', [RegistrationController::class, 'store']);
    Route::get('/my-registrations', [RegistrationController::class, 'myRegistrations']);
    Route::post('/registrations/{id}/reupload', [RegistrationController::class, 'reuploadProof']);

    // 🔥 PROTECTED VIDEO: Get signed streaming URL (requires auth)
    Route::post('/video/signed-url', [VideoStreamController::class, 'getSignedUrl']);

    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read', [NotificationController::class, 'markAllAsRead']);
    Route::get('/withdrawals/stats', [WithdrawalController::class, 'stats']);
    Route::get('/withdrawals', [WithdrawalController::class, 'index']);
    Route::post('/withdrawals', [WithdrawalController::class, 'store']);
    Route::post('/withdrawals/{id}/approve', [WithdrawalController::class, 'approve']);
    Route::post('/withdrawals/{id}/reject', [WithdrawalController::class, 'reject']);

    // Stats Global (dipindah ke Dashboard untuk admin)
    Route::get('/dashboard', [AdminDashboard::class, 'index']);
    
    // 🔥 API KERANJANG BELANJA (CART) 🔥
    Route::get('/cart', [CartController::class, 'index']);
    Route::post('/cart', [CartController::class, 'store']);
    Route::delete('/cart/{id}', [CartController::class, 'destroy']); // 🔥 RUTE DELETE DITAMBAHKAN 🔥
    Route::get('/recommendations/cart', [\App\Http\Controllers\Api\RecommendationController::class, 'forCart']);

    Route::get('/checkout/payment-channels', [EProductCheckoutController::class, 'getPaymentChannels']);
    Route::post('/checkout/e-product', [EProductCheckoutController::class, 'purchaseEProduct']);
    
    Route::get('/my-e-products', [EProductController::class, 'myProducts']);
    Route::get('/my-e-products/{slug}', [EProductController::class, 'myProductDetail']);
    Route::get('/my-e-products/materials/{id}/download', [EProductController::class, 'downloadMaterial']);
    Route::get('/my-e-products/materials/{id}/download-url', [EProductController::class, 'getDownloadUrl']);

    Route::post('/e-products/{id}/reviews', [EProductController::class, 'submitReview']);
    
    Route::get('/my-eproduct-transactions', [EProductController::class, 'myTransactions']);
    Route::post('/e-product-transactions/{id}/reupload', [EProductCheckoutController::class, 'reuploadPaymentProofEProduct']);

    // 🔥 KURSUS ONLINE (MEMBER) 🔥
    Route::post('/checkout/course', [EProductCheckoutController::class, 'purchaseCourse']);

    Route::get('/my-courses', [CourseController::class, 'myCourses']);
    Route::get('/my-certificates/courses', [\App\Http\Controllers\Api\CertificateController::class, 'myCourseCertificates']);
    Route::get('/my-course-transactions', [CourseController::class, 'myTransactions']);
    Route::post('/course-transactions/{id}/reupload', [EProductCheckoutController::class, 'reuploadPaymentProofCourse']);
    Route::get('/courses/{slug}/learn', [CourseController::class, 'learnCourse']);
    Route::post('/courses/progress', [CourseController::class, 'markProgress']);
    // Aliases agar frontend LearnClient.tsx kompatibel
    Route::get('/my-courses/{slug}/learn', [CourseController::class, 'learnCourse']);
    Route::post('/my-courses/{slug}/progress', [CourseController::class, 'markProgressBySlug']);
    
    // Ujian Akhir (Member)
    Route::get('/my-courses/{slug}/exam', [\App\Http\Controllers\Api\ExamController::class, 'getExam']);
    Route::post('/my-courses/{slug}/exam/submit', [\App\Http\Controllers\Api\ExamController::class, 'submitExam']);
    // Download file lesson — dipindah ke public route (line ~80) karena browser <a target="_blank">
    // tidak bisa kirim Authorization header. Auth via ?token= di controller.

    // Rating / Review kursus
    Route::post('/courses/{slug}/reviews', [CourseController::class, 'submitReview']);
    Route::get('/courses/{slug}/reviews', [CourseController::class, 'getReviews']);

    // Diskusi / Q&A
    Route::get('/courses/lessons/{lessonId}/comments', [LessonCommentController::class, 'index']);
    Route::post('/courses/lessons/{lessonId}/comments', [LessonCommentController::class, 'store']);
    Route::delete('/courses/lessons/comments/{id}', [LessonCommentController::class, 'destroy']);

    // 🔥 AI MENTOR 🔥
    Route::get('/courses/lessons/{lessonId}/mentor-chats', [CourseController::class, 'getMentorChats']);
    Route::delete('/courses/lessons/{lessonId}/mentor-chats', [CourseController::class, 'clearMentorChats']);
    Route::post('/courses/lessons/{lessonId}/mentor', [CourseController::class, 'askMentor']);

    Route::get('/my-events/{slug}/certificate', [MyEventController::class, 'certificate'])->middleware('throttle:20,1');
    Route::get('/my-events/{slug}', [MyEventController::class, 'show']);
    Route::get('/my-events/{slug}/download-poster', [MyEventController::class, 'downloadPoster']);
    Route::get('/my-events/materials/{id}/download', [MyEventController::class, 'downloadMaterial']);
});

// =========================================================================
// SECTION 3A: RUTE BERSAMA (Superadmin | Creator)
// =========================================================================
Route::middleware(['auth:sanctum', 'role:superadmin|creator'])->prefix('admin')->group(function () {
    Route::get('/dashboard', [AdminDashboard::class, 'index']);
    Route::post('/upload-image', [ImageUploadController::class, 'upload']);
    
    Route::get('/global-search', [AdminGlobalSearch::class, 'search']);
    Route::get('/notifications', [AdminNotification::class, 'index']);
    Route::post('/notifications/read', [AdminNotification::class, 'markAllAsRead']);

    // Profil Admin
    Route::post('/profile', [ProfileController::class, 'update']);

    // E-Products (Creator & Superadmin)
    Route::get('/e-product-categories', [AdminEProductCategory::class, 'index']);
    Route::get('/e-products', [AdminEProduct::class, 'index']);
    Route::get('/e-products/{id}', [AdminEProduct::class, 'show']);
    Route::post('/e-products', [AdminEProduct::class, 'store']);
    Route::post('/e-products/{id}', [AdminEProduct::class, 'update']); 
    Route::delete('/e-products/{id}', [AdminEProduct::class, 'destroy']);
    Route::get('/e-products/{id}/broadcast-stats', [AdminEProduct::class, 'broadcastStats']);
    Route::post('/e-products/{id}/broadcast-send', [AdminEProduct::class, 'broadcastSend']);
    Route::get('/e-products/{id}/broadcast-recipients', [AdminEProduct::class, 'broadcastRecipients']);
    Route::post('/e-product-materials', [AdminEProductMaterial::class, 'store']);
    Route::delete('/e-product-materials/{id}', [AdminEProductMaterial::class, 'destroy']);

    // Courses (Creator & Superadmin)
    Route::get('/course-categories', [AdminCourseCategory::class, 'index']);
    Route::get('/courses', [AdminCourse::class, 'index']);
    Route::get('/courses/{id}', [AdminCourse::class, 'show']);
    Route::post('/courses', [AdminCourse::class, 'store']);
    Route::post('/courses/{id}', [AdminCourse::class, 'update']);
    Route::delete('/courses/{id}', [AdminCourse::class, 'destroy']);
    Route::post('/courses/{courseId}/sections', [AdminCourseSection::class, 'store']);
    Route::put('/courses/{courseId}/sections/{sectionId}', [AdminCourseSection::class, 'update']);
    Route::delete('/courses/{courseId}/sections/{sectionId}', [AdminCourseSection::class, 'destroy']);
    Route::post('/courses/{courseId}/lessons', [AdminCourseLesson::class, 'store']);
    Route::post('/courses/{courseId}/lessons/{lessonId}', [AdminCourseLesson::class, 'update']); 
    Route::put('/courses/{courseId}/lessons/{lessonId}', [AdminCourseLesson::class, 'update']);
    Route::delete('/courses/{courseId}/lessons/{lessonId}', [AdminCourseLesson::class, 'destroy']);
    Route::get('/courses/{courseId}/lessons/{lessonId}/download', [AdminCourseLesson::class, 'downloadFile']);

    // 🔥 CHUNKED UPLOAD (untuk file video besar)
    Route::post('/chunked-upload/chunk', [\App\Http\Controllers\Api\Admin\ChunkedUploadController::class, 'uploadChunk']);
    Route::post('/chunked-upload/merge', [\App\Http\Controllers\Api\Admin\ChunkedUploadController::class, 'mergeChunks']);

    // Ujian / Kuis (Creator & Superadmin)
    Route::get('/courses/{courseId}/exam', [\App\Http\Controllers\Api\AdminExamController::class, 'show']);
    Route::post('/courses/{courseId}/exam', [\App\Http\Controllers\Api\AdminExamController::class, 'storeOrUpdate']);
    Route::post('/courses/exams/{examId}/questions', [\App\Http\Controllers\Api\AdminExamController::class, 'storeQuestion']);
    Route::put('/courses/exams/questions/{questionId}', [\App\Http\Controllers\Api\AdminExamController::class, 'updateQuestion']);
    Route::delete('/courses/exams/questions/{questionId}', [\App\Http\Controllers\Api\AdminExamController::class, 'destroyQuestion']);

    // Ruang Diskusi Q&A (Creator & Superadmin)
    Route::get('/discussions', [\App\Http\Controllers\Api\AdminDiscussionController::class, 'index']);
    Route::post('/discussions/{id}/reply', [\App\Http\Controllers\Api\AdminDiscussionController::class, 'reply']);
    Route::delete('/discussions/{id}', [\App\Http\Controllers\Api\AdminDiscussionController::class, 'destroy']);

    // Transactions (Creator & Superadmin)
    Route::get('/e-product-transactions', [\App\Http\Controllers\Api\Admin\EProductTransactionController::class, 'index']);
    Route::post('/e-product-transactions/{id}/mark-paid', [\App\Http\Controllers\Api\Admin\EProductTransactionController::class, 'markAsPaid']);
    Route::post('/e-product-transactions/{id}/reject', [\App\Http\Controllers\Api\Admin\EProductTransactionController::class, 'reject']);
    Route::get('/e-product-transactions/export', [\App\Http\Controllers\Api\Admin\EProductTransactionController::class, 'exportPdf']); 
    
    Route::get('/course-transactions', [\App\Http\Controllers\Api\Admin\CourseTransactionController::class, 'index']);
    Route::post('/course-transactions/{id}/mark-paid', [\App\Http\Controllers\Api\Admin\CourseTransactionController::class, 'markAsPaid']);
    Route::post('/course-transactions/{id}/reject', [\App\Http\Controllers\Api\Admin\CourseTransactionController::class, 'reject']);

    // Articles (Creator & Superadmin)
    Route::get('/article-categories', [AdminCategory::class, 'index']);
    Route::get('/articles', [AdminArticle::class, 'index']);
    Route::get('/articles/{id}', [AdminArticle::class, 'show']); 
    Route::post('/articles', [AdminArticle::class, 'store']);
    Route::post('/articles/{id}', [AdminArticle::class, 'update']); 
    Route::delete('/articles/{id}', [AdminArticle::class, 'destroy']);

    // Task Management (Creator & Superadmin)
    Route::get('/tasks', [\App\Http\Controllers\Api\Admin\TaskController::class, 'index']);
    Route::post('/tasks', [\App\Http\Controllers\Api\Admin\TaskController::class, 'store']);
    Route::put('/tasks/{id}', [\App\Http\Controllers\Api\Admin\TaskController::class, 'update']);
    Route::post('/tasks/{id}/toggle', [\App\Http\Controllers\Api\Admin\TaskController::class, 'toggleStatus']);
    Route::post('/tasks/{id}/move', [\App\Http\Controllers\Api\Admin\TaskController::class, 'moveTask']);
    Route::delete('/tasks/{id}', [\App\Http\Controllers\Api\Admin\TaskController::class, 'destroy']);
    // Subtasks
    Route::post('/tasks/{taskId}/subtasks', [\App\Http\Controllers\Api\Admin\TaskController::class, 'addSubtask']);
    Route::post('/tasks/{taskId}/subtasks/{subtaskId}/toggle', [\App\Http\Controllers\Api\Admin\TaskController::class, 'toggleSubtask']);
    Route::delete('/tasks/{taskId}/subtasks/{subtaskId}', [\App\Http\Controllers\Api\Admin\TaskController::class, 'deleteSubtask']);
    // Comments
    Route::post('/tasks/{taskId}/comments', [\App\Http\Controllers\Api\Admin\TaskController::class, 'addComment']);
    Route::delete('/tasks/{taskId}/comments/{commentId}', [\App\Http\Controllers\Api\Admin\TaskController::class, 'deleteComment']);
});

// =========================================================================
// SECTION 3B: RUTE EKSKLUSIF SUPERADMIN (EVENTS, REPORTS, DLL)
// =========================================================================
Route::middleware(['auth:sanctum', 'role:superadmin'])->prefix('admin')->group(function () {

    // AI ASSISTANT: basis pengetahuan & statistik chatbot
    // Rekomendasi & bundling (Apriori), popularitas, statistik pengingat kursus
    Route::get('/recommendations', [\App\Http\Controllers\Api\RecommendationController::class, 'adminOverview']);
    Route::post('/recommendations/rebuild', [\App\Http\Controllers\Api\RecommendationController::class, 'adminRebuild'])
        ->middleware('throttle:6,1');

    Route::get('/ai/knowledge', [\App\Http\Controllers\Api\Admin\AiAssistantController::class, 'knowledgeIndex']);
    Route::post('/ai/knowledge', [\App\Http\Controllers\Api\Admin\AiAssistantController::class, 'knowledgeStore']);
    Route::put('/ai/knowledge/{id}', [\App\Http\Controllers\Api\Admin\AiAssistantController::class, 'knowledgeUpdate']);
    Route::delete('/ai/knowledge/{id}', [\App\Http\Controllers\Api\Admin\AiAssistantController::class, 'knowledgeDestroy']);
    Route::get('/ai/stats', [\App\Http\Controllers\Api\Admin\AiAssistantController::class, 'stats']);
    Route::post('/ai/embeddings/reindex', [\App\Http\Controllers\Api\Admin\AiAssistantController::class, 'reindexEmbeddings'])
        ->middleware('throttle:6,1'); // memakai kuota embedding Gemini
    Route::get('/ai/settings', [\App\Http\Controllers\Api\Admin\AiAssistantController::class, 'settings']);
    Route::put('/ai/settings', [\App\Http\Controllers\Api\Admin\AiAssistantController::class, 'updateSettings']);
    Route::post('/ai/settings/test-model', [\App\Http\Controllers\Api\Admin\AiAssistantController::class, 'testModel'])
        ->middleware('throttle:10,1'); // tiap tes memakai kuota Gemini

    Route::get('/events', [AdminEvent::class, 'index']);
    Route::get('/events/{id}', [AdminEvent::class, 'show']);
    Route::post('/events', [AdminEvent::class, 'store']);
    Route::post('/events/{id}', [AdminEvent::class, 'update']); 
    Route::delete('/events/{id}', [AdminEvent::class, 'destroy']);
    
    Route::post('/materials', [AdminMaterial::class, 'store']);
    Route::delete('/materials/{id}', [AdminMaterial::class, 'destroy']);
    
    Route::post('/speakers', [AdminSpeaker::class, 'store']); 
    Route::delete('/speakers/{id}', [AdminSpeaker::class, 'destroy']);

    Route::get('/registrations', [AdminReg::class, 'index']);
    Route::get('/registrations/export/{eventId}', [AdminReg::class, 'export']);
    Route::post('/registrations/{id}/verify', [AdminReg::class, 'verify']);
    Route::post('/registrations/{id}/reject', [AdminReg::class, 'reject']); 
    Route::post('/registrations/{id}/pending', [AdminReg::class, 'markAsPending']); 
    
    Route::put('/registrations/{id}/tier', [AdminReg::class, 'changeTier']);

    // ADVERTISEMENTS
    Route::get('/advertisements', [AdminAd::class, 'index']);
    Route::post('/advertisements', [AdminAd::class, 'store']);
    Route::post('/advertisements/{id}', [AdminAd::class, 'update']);
    Route::patch('/advertisements/{id}/toggle', [AdminAd::class, 'toggleActive']);
    Route::delete('/advertisements/{id}', [AdminAd::class, 'destroy']);

    Route::get('/transactions', [AdminTransaction::class, 'index']);
    Route::get('/tickets', [AdminTicket::class, 'index']);
    Route::post('/tickets/scan', [AdminTicket::class, 'check']);
    Route::get('/reports', [AdminReport::class, 'index']);
    Route::get('/reports/export', [AdminReport::class, 'export']);

    // Kelola User
    Route::get('/users', [AdminUser::class, 'index']);
    Route::post('/users', [AdminUser::class, 'store']); 
    Route::put('/users/{id}', [AdminUser::class, 'update']); 
    Route::post('/users/{id}/reset-password', [AdminUser::class, 'resetPassword']);
    Route::delete('/users/{id}', [AdminUser::class, 'destroy']);
    
    Route::post('/article-categories', [AdminCategory::class, 'store']);
    Route::put('/article-categories/{id}', [AdminCategory::class, 'update']);
    Route::delete('/article-categories/{id}', [AdminCategory::class, 'destroy']);

    Route::post('/e-product-categories', [AdminEProductCategory::class, 'store']);
    Route::put('/e-product-categories/{id}', [AdminEProductCategory::class, 'update']);
    Route::delete('/e-product-categories/{id}', [AdminEProductCategory::class, 'destroy']);

    // 🔥 KURSUS ONLINE (ADMIN) 🔥
    Route::post('/course-categories', [AdminCourseCategory::class, 'store']);
    Route::put('/course-categories/{id}', [AdminCourseCategory::class, 'update']);
    Route::delete('/course-categories/{id}', [AdminCourseCategory::class, 'destroy']);

    // 🎟️ VOUCHER (Superadmin Only)
    Route::get('/vouchers', [AdminVoucherController::class, 'index']);
    Route::post('/vouchers', [AdminVoucherController::class, 'store']);
    Route::put('/vouchers/{id}', [AdminVoucherController::class, 'update']);
    Route::delete('/vouchers/{id}', [AdminVoucherController::class, 'destroy']);
    Route::patch('/vouchers/{id}/toggle', [AdminVoucherController::class, 'toggleActive']);
});