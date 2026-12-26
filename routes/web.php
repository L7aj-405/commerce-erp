<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\FreshAuthenticationController;
use App\Http\Controllers\Auth\GoogleAuthenticationController;
use App\Http\Controllers\Auth\InvitationAcceptController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\Catalog\BrandController;
use App\Http\Controllers\Catalog\CategoryController;
use App\Http\Controllers\Catalog\NonStockItemController;
use App\Http\Controllers\Catalog\ProductController;
use App\Http\Controllers\Catalog\ProductCostController;
use App\Http\Controllers\Catalog\ProductImportController;
use App\Http\Controllers\Catalog\ProductVariantController;
use App\Http\Controllers\Catalog\TaxRateController;
use App\Http\Controllers\Catalog\UnitOfMeasureController;
use App\Http\Controllers\Commissions\MyCommissionController;
use App\Http\Controllers\Contacts\ContactSettingsController;
use App\Http\Controllers\Contacts\OrganizationContactController;
use App\Http\Controllers\Contacts\PartyController;
use App\Http\Controllers\Documents\CreditNoteController;
use App\Http\Controllers\Documents\DeliveryNoteController;
use App\Http\Controllers\Documents\DocumentEmailController;
use App\Http\Controllers\Documents\DocumentOpenController;
use App\Http\Controllers\Documents\DocumentProfileController;
use App\Http\Controllers\Documents\DocumentRenderingController;
use App\Http\Controllers\Documents\DocumentStampController;
use App\Http\Controllers\Documents\DocumentTemplateStudioController;
use App\Http\Controllers\Documents\InvoiceController;
use App\Http\Controllers\Documents\InvoiceCorrectionLineController;
use App\Http\Controllers\Documents\SourcedInvoiceController;
use App\Http\Controllers\Exports\ExportStudioController;
use App\Http\Controllers\Finance\CommissionDashboardController;
use App\Http\Controllers\Finance\CommissionLedgerController;
use App\Http\Controllers\Finance\CommissionRuleController;
use App\Http\Controllers\Finance\CustomerAccountsController;
use App\Http\Controllers\Finance\CustomerAdvancesController;
use App\Http\Controllers\Finance\CustomerCreditController;
use App\Http\Controllers\Finance\CustomerInstrumentsController;
use App\Http\Controllers\Finance\CustomerRemindersController;
use App\Http\Controllers\Finance\FinanceAccountingPackageController;
use App\Http\Controllers\Finance\FinanceClientsController;
use App\Http\Controllers\Finance\FinanceDashboardController;
use App\Http\Controllers\Finance\FinanceExpectedCollectionController;
use App\Http\Controllers\Finance\FinanceExportController;
use App\Http\Controllers\Finance\FinanceJournalController;
use App\Http\Controllers\Finance\FinanceMonthlySituationController;
use App\Http\Controllers\Finance\FinanceMonthReviewController;
use App\Http\Controllers\Finance\FinancePaymentInstrumentController;
use App\Http\Controllers\Finance\FinanceRecurringObligationController;
use App\Http\Controllers\Finance\FinanceSupplierInstallmentController;
use App\Http\Controllers\Finance\FinanceWorkspaceController;
use App\Http\Controllers\Finance\FinancialAccountMovementController;
use App\Http\Controllers\Finance\SupplierInvoiceAttachmentController;
use App\Http\Controllers\Finance\SupplierInvoiceController;
use App\Http\Controllers\Finance\SupplierInvoiceVariantSearchController;
use App\Http\Controllers\FollowUps\AttentionController;
use App\Http\Controllers\FollowUps\FollowUpController;
use App\Http\Controllers\FollowUps\FollowUpRecurringController;
use App\Http\Controllers\FollowUps\FollowUpTemplateController;
use App\Http\Controllers\FollowUps\TeamWorkController;
use App\Http\Controllers\Integrations\WooCommerceIntegrationController;
use App\Http\Controllers\Integrations\WooCommerceStockTaskController;
use App\Http\Controllers\Inventory\InventoryMovementController;
use App\Http\Controllers\Inventory\InventoryReservationController;
use App\Http\Controllers\Inventory\InventoryStockController;
use App\Http\Controllers\Inventory\StockTransferController;
use App\Http\Controllers\Inventory\TransferRequestController;
use App\Http\Controllers\Inventory\WarehouseController;
use App\Http\Controllers\Inventory\WarehouseReplenishmentController;
use App\Http\Controllers\Mcp\McpInvoiceDocumentController;
use App\Http\Controllers\Mcp\McpQuotationDocumentController;
use App\Http\Controllers\Mcp\OAuth\McpOAuthAuthorizationController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\OrganizationInvitationController;
use App\Http\Controllers\OrganizationMembershipController;
use App\Http\Controllers\Payments\FinancialAccountController;
use App\Http\Controllers\Payments\PaymentController;
use App\Http\Controllers\PlatformController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\Procurement\OutOfStockArticleController;
use App\Http\Controllers\Procurement\ProcurementController;
use App\Http\Controllers\Procurement\PurchaseOrderController;
use App\Http\Controllers\Procurement\ProcurementAttachmentController;
use App\Http\Controllers\Procurement\PurchaseOrderDocumentController;
use App\Http\Controllers\Procurement\PurchasingArchiveController;
use App\Http\Controllers\Procurement\SharedPurchasingDocumentController;
use App\Http\Controllers\Procurement\SupplierConsultationController;
use App\Http\Controllers\Procurement\ReplenishmentController;
use App\Http\Controllers\Procurement\QuotationSupplierRequestController;
use App\Http\Controllers\Procurement\SupplierCatalogController;
use App\Http\Controllers\Procurement\SupplierController;
use App\Http\Controllers\Promotions\PromotionController;
use App\Http\Controllers\PublicLegalController;
use App\Http\Controllers\Quotations\QuotationController;
use App\Http\Controllers\Quotations\QuotationConversionController;
use App\Http\Controllers\Quotations\QuotationEmailController;
use App\Http\Controllers\Quotations\QuotationLineController;
use App\Http\Controllers\Quotations\QuotationRenderingController;
use App\Http\Controllers\Quotations\QuotationSettingsController;
use App\Http\Controllers\Quotations\QuotationSourcingController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\Sales\CustomerController;
use App\Http\Controllers\Sales\CustomerExchangeController;
use App\Http\Controllers\Sales\CustomerReturnController;
use App\Http\Controllers\Sales\FulfillmentController;
use App\Http\Controllers\Sales\PosOrderCompletionController;
use App\Http\Controllers\Sales\SalesOrderController;
use App\Http\Controllers\Sales\SalesOrderCustomerController;
use App\Http\Controllers\Sales\SalesOrderLifecycleController;
use App\Http\Controllers\Sales\SalesOrderLineController;
use App\Http\Controllers\Settings\ActiveSessionController;
use App\Http\Controllers\Settings\ActivityAuditController;
use App\Http\Controllers\Settings\CommercialPolicyController;
use App\Http\Controllers\Settings\FinanceExperienceController;
use App\Http\Controllers\Settings\InventoryIntegrityController;
use App\Http\Controllers\Settings\McpConnectionController;
use App\Http\Controllers\Settings\NotificationPreferenceController;
use App\Http\Controllers\Settings\OrganizationBackupCloudController;
use App\Http\Controllers\Settings\OrganizationBackupController;
use App\Http\Controllers\Settings\OrganizationDataResetController;
use App\Http\Controllers\Settings\OrganizationDocumentStampController;
use App\Http\Controllers\Settings\OrganizationFulfillmentModeController;
use App\Http\Controllers\Settings\OrganizationMailSettingController;
use App\Http\Controllers\Settings\OrganizationTimezoneController;
use App\Http\Controllers\Settings\PasswordController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\ReturnPolicyController;
use App\Http\Controllers\Settings\SystemHealthController;
use App\Http\Controllers\Settings\TrustedTwoFactorDeviceController;
use App\Http\Controllers\Settings\TwoFactorAuthenticationController;
use App\Http\Controllers\StoreController;
use App\Http\Controllers\StoreMembershipController;
use App\Http\Controllers\TenantContextController;
use App\Http\Controllers\Timeline\ActivityTimelineController;
use App\Http\Controllers\UsersAccessController;
use App\Http\Middleware\PersistFinanceContext;
use App\Http\Middleware\ValidateMcpDocumentSignature;
use App\Support\LegalMetadata;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route('platform.index');
    }

    return Inertia::render('Home', [
        'productName' => LegalMetadata::props()['productName'],
        'legalLinks' => LegalMetadata::links(),
    ]);
})->name('home');

Route::get('/privacy', [PublicLegalController::class, 'privacy'])->name('privacy');
Route::get('/terms', [PublicLegalController::class, 'terms'])->name('terms');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('login.store');

    Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/register', [RegisteredUserController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('register.store');

    Route::get('/auth/google/redirect', [GoogleAuthenticationController::class, 'redirect'])
        ->middleware('throttle:10,1')
        ->name('auth.google.redirect');
    Route::get('/auth/google/callback', [GoogleAuthenticationController::class, 'callback'])
        ->middleware('throttle:20,1')
        ->name('auth.google.callback');

    // §3 — forgot/reset password. Both endpoints are throttled independently
    // of the Password broker's own per-email throttle (config('auth.passwords
    // .users.throttle')), which limits repeat emails to the SAME address —
    // this route-level throttle limits total attempts from one IP instead.
    Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('password.email');
    Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])->name('password.reset');
    Route::post('/reset-password', [NewPasswordController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('password.update');

    // §E4 — reached only mid-login, after the password check but before a
    // 2FA-enabled account gets an authenticated session (no Auth::check() yet,
    // so this cannot live behind `auth`; `guest` is exactly the right gate).
    Route::get('/two-factor-challenge', [TwoFactorChallengeController::class, 'create'])->name('two-factor.challenge.show');
    Route::post('/two-factor-challenge', [TwoFactorChallengeController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('two-factor.challenge.store');
});

// Invitation acceptance is reachable whether or not the visitor is currently
// authenticated (a brand-new invitee has no account yet; an existing user may
// already be logged in as themselves) — so it sits outside both the `guest`
// and `auth` groups, like the public signed-PDF routes below. The random
// token in the URL is the authorization.
Route::get('/invitations/{token}', [InvitationAcceptController::class, 'show'])
    ->middleware('throttle:30,1')
    ->name('invitations.accept');
Route::post('/invitations/{token}', [InvitationAcceptController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('invitations.accept.store');

// Logout and the verification flow itself must stay reachable by an
// authenticated-but-unverified user — they cannot live inside the `verified`
// group below (a locked-out user could never log out or verify).
Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

    Route::get('/email/verify', EmailVerificationPromptController::class)->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');
    Route::post('/email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('verification.send');

    // §E8 — the "confirm your password" step before a sensitive account
    // action (see the `password.confirm` middleware on the 2FA routes below).
    Route::get('/confirm-password', [ConfirmablePasswordController::class, 'show'])->name('password.confirm');
    Route::post('/confirm-password', [ConfirmablePasswordController::class, 'store'])->middleware('throttle:6,1');

    Route::get('/security/confirm', [FreshAuthenticationController::class, 'show'])->name('security.confirm');
    Route::get('/security/confirm/status', [FreshAuthenticationController::class, 'status'])
        ->middleware('throttle:30,1')->name('security.confirm.status');
    Route::post('/security/confirm/password', [FreshAuthenticationController::class, 'password'])
        ->middleware('throttle:6,1')->name('security.confirm.password');
    Route::post('/security/confirm/two-factor', [FreshAuthenticationController::class, 'twoFactor'])
        ->middleware('throttle:6,1')->name('security.confirm.two-factor');
    Route::get('/security/confirm/google', [FreshAuthenticationController::class, 'googleRedirect'])
        ->middleware('throttle:6,1')->name('security.confirm.google');
    Route::get('/security/confirm/google/callback', [FreshAuthenticationController::class, 'googleCallback'])
        ->middleware('throttle:10,1')->name('security.confirm.google.callback');
});

// Every business route in the ERP requires a verified email (§C — existing
// users were backfilled with email_verified_at at migration time, so this is
// non-breaking for accounts that predate the requirement; only newly
// registered, still-unverified accounts are actually gated by it).
Route::middleware(['auth', 'verified', 'two-factor.policy'])->group(function () {
    Route::get('/platform', PlatformController::class)->name('platform.index');
    // Design-system gallery for UI QA. Registered only in local; static demo props, no data access.
    if (app()->isLocal()) {
        Route::get('/dev/ui', fn () => Inertia::render('Dev/UiGallery'))->name('dev.ui');
    }
    Route::get('/activity', ActivityAuditController::class)->name('activity.index');
    Route::get('/system-health', SystemHealthController::class)->name('system-health.index');
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/feed', [NotificationController::class, 'feed'])->name('notifications.feed');
    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::patch('/notifications/{notification}/unread', [NotificationController::class, 'markUnread'])->name('notifications.unread');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
    Route::get('/account/notifications', [NotificationPreferenceController::class, 'edit'])->name('notifications.preferences.edit');
    Route::put('/account/notifications', [NotificationPreferenceController::class, 'update'])->name('notifications.preferences.update');
    // Unified Contacts (Phase 2). /contacts/parties/{party} is ALWAYS a Party id; the legacy numeric /contacts/{contact} (an
    // OrganizationContact id) is only resolved through its own party_id and redirected. Static paths first, so they never match {contact}.
    Route::get('/contacts', [PartyController::class, 'index'])->name('contacts.index');
    Route::get('/contacts/create', [PartyController::class, 'create'])->name('contacts.create');
    Route::get('/contacts/settings', [ContactSettingsController::class, 'index'])->name('contacts.settings');
    Route::post('/contacts/settings/roles', [ContactSettingsController::class, 'storeRole'])->name('contacts.settings.roles.store');
    Route::post('/contacts/settings/roles/{role}/deactivate', [ContactSettingsController::class, 'deactivateRole'])->whereNumber('role')->name('contacts.settings.roles.deactivate');
    Route::post('/contacts/settings/payment-terms', [ContactSettingsController::class, 'storeTerm'])->name('contacts.settings.terms.store');
    Route::get('/contacts/candidates', [PartyController::class, 'candidates'])->name('contacts.candidates');
    Route::get('/contacts/lookup', [OrganizationContactController::class, 'lookup'])->name('contacts.lookup');
    Route::post('/contacts/parties', [PartyController::class, 'store'])->name('contacts.parties.store');
    Route::prefix('/contacts/parties/{party}')->whereNumber('party')->group(function () {
        Route::get('/', [PartyController::class, 'show'])->name('contacts.parties.show');
        Route::get('/edit', [PartyController::class, 'edit'])->name('contacts.parties.edit');
        Route::patch('/', [PartyController::class, 'update'])->name('contacts.parties.update');
        Route::post('/roles', [PartyController::class, 'addRoles'])->name('contacts.parties.roles.add');
        Route::delete('/roles/{role}', [PartyController::class, 'removeRole'])->whereNumber('role')->name('contacts.parties.roles.remove');
        Route::post('/relationships', [PartyController::class, 'addRelationship'])->name('contacts.parties.relationships.add');
        Route::post('/archive', [PartyController::class, 'archive'])->name('contacts.parties.archive');
        Route::post('/restore', [PartyController::class, 'restore'])->name('contacts.parties.restore');
        Route::post('/payment-terms', [PartyController::class, 'assignTerm'])->name('contacts.parties.terms.assign');
    });
    Route::resource('contacts', OrganizationContactController::class)->only(['store', 'show', 'edit', 'update'])->whereNumber('contact');
    Route::delete('/contacts/{contact}', [OrganizationContactController::class, 'destroy'])->name('contacts.destroy');
    Route::get('/work', [FollowUpController::class, 'index'])->name('follow-ups.index');
    Route::post('/work', [FollowUpController::class, 'store'])->name('follow-ups.store');
    Route::patch('/work/{followUp}', [FollowUpController::class, 'update'])->name('follow-ups.update');
    Route::post('/work/{followUp}/transition', [FollowUpController::class, 'transition'])->name('follow-ups.transition');
    Route::post('/work/{followUp}/shipment-outcome', [FollowUpController::class, 'shipmentOutcome'])->name('follow-ups.shipment-outcome');
    Route::post('/work/{followUp}/open-quotation', [FollowUpController::class, 'openQuotation'])->name('follow-ups.open-quotation');
    Route::post('/work/{followUp}/open-invoice', [FollowUpController::class, 'openInvoice'])->name('follow-ups.open-invoice');
    Route::post('/work/{followUp}/open-sales-order', [FollowUpController::class, 'openSalesOrder'])->name('follow-ups.open-sales-order');
    Route::get('/work/team', [TeamWorkController::class, 'index'])->name('follow-ups.team.index');
    Route::get('/work/team/{member}', [TeamWorkController::class, 'show'])->name('follow-ups.team.show');
    Route::get('/timeline/{subject}/{id}', [ActivityTimelineController::class, 'index'])->whereNumber('id')->name('timeline.index');
    Route::post('/documents/open/{type}/{id}', DocumentOpenController::class)->whereNumber('id')->name('documents.open');
    Route::get('/work/attention', [AttentionController::class, 'index'])->name('attention.index');
    Route::post('/work/attention/{attentionItem}/snooze', [AttentionController::class, 'snooze'])->name('attention.snooze');
    Route::post('/work/attention/{attentionItem}/dismiss', [AttentionController::class, 'dismiss'])->name('attention.dismiss');
    Route::post('/work/attention/{attentionItem}/claim', [AttentionController::class, 'claim'])->name('attention.claim');
    Route::post('/work/attention/{attentionItem}/assign', [AttentionController::class, 'assign'])->name('attention.assign');
    Route::post('/work/attention/{attentionItem}/follow-up', [AttentionController::class, 'followUp'])->name('attention.follow-up');
    Route::post('/work/attention/{attentionItem}/open-quotation', [AttentionController::class, 'openQuotation'])->name('attention.open-quotation');
    Route::post('/work/attention/{attentionItem}/open-invoice', [AttentionController::class, 'openInvoice'])->name('attention.open-invoice');
    Route::post('/work/attention/{attentionItem}/open-sales-order', [AttentionController::class, 'openSalesOrder'])->name('attention.open-sales-order');
    Route::get('/work/recurring', [FollowUpRecurringController::class, 'index'])->name('follow-ups.recurring.index');
    Route::post('/work/recurring', [FollowUpRecurringController::class, 'store'])->name('follow-ups.recurring.store');
    Route::patch('/work/recurring/{recurringRule}', [FollowUpRecurringController::class, 'update'])->name('follow-ups.recurring.update');
    Route::post('/work/recurring/{recurringRule}/transition', [FollowUpRecurringController::class, 'transition'])->name('follow-ups.recurring.transition');
    Route::get('/work/templates', [FollowUpTemplateController::class, 'index'])->name('follow-ups.templates.index');
    Route::post('/work/templates', [FollowUpTemplateController::class, 'store'])->name('follow-ups.templates.store');
    Route::patch('/work/templates/{followUpTemplate}', [FollowUpTemplateController::class, 'update'])->name('follow-ups.templates.update');
    Route::get('/document-profile', [DocumentProfileController::class, 'edit'])->name('document-profile.edit');
    Route::put('/document-profile', [DocumentProfileController::class, 'update'])->name('document-profile.update');
    Route::put('/organization-timezone', [OrganizationTimezoneController::class, 'update'])->name('organization-timezone.update');
    Route::put('/organization-fulfillment-mode', [OrganizationFulfillmentModeController::class, 'update'])->name('organization-fulfillment-mode.update');
    Route::get('/document-profile/studio', [DocumentTemplateStudioController::class, 'edit'])->name('document-profile.studio.edit');
    Route::post('/document-profile/studio/preview', [DocumentTemplateStudioController::class, 'preview'])
        ->middleware('throttle:20,1')
        ->name('document-profile.studio.preview');
    Route::put('/document-profile/studio', [DocumentTemplateStudioController::class, 'update'])->name('document-profile.studio.update');
    Route::delete('/document-profile/studio', [DocumentTemplateStudioController::class, 'reset'])->name('document-profile.studio.reset');
    Route::get('/customer-credit-settings', [CustomerCreditController::class, 'policy'])->name('customer-credit-settings.edit');
    Route::get('/settings/finance-experience', [FinanceExperienceController::class, 'show'])->name('settings.finance-experience.show');
    Route::put('/settings/finance-experience', [FinanceExperienceController::class, 'update'])->name('settings.finance-experience.update');
    Route::get('/quotation-settings', [QuotationSettingsController::class, 'edit'])->name('quotation-settings.edit');
    Route::put('/quotation-settings', [QuotationSettingsController::class, 'update'])->name('quotation-settings.update');
    Route::get('/email-settings', [OrganizationMailSettingController::class, 'edit'])->name('email-settings.edit');
    Route::put('/email-settings', [OrganizationMailSettingController::class, 'update'])
        ->middleware('throttle:6,1')->name('email-settings.update');
    // CP-01 « Paramètres commerciaux »: the central commercial policy page (credit and return editors stay linked from it).
    Route::get('/settings/commercial-policies', [CommercialPolicyController::class, 'show'])->name('settings.commercial-policies.show');
    Route::put('/settings/commercial-policies/invoicing', [CommercialPolicyController::class, 'updateInvoicing'])->middleware('throttle:20,1')->name('settings.commercial-policies.invoicing');
    Route::put('/settings/commercial-policies/terms', [CommercialPolicyController::class, 'updateTerms'])->middleware('throttle:20,1')->name('settings.commercial-policies.terms');
    Route::put('/settings/commercial-policies/purchasing', [CommercialPolicyController::class, 'updatePurchasing'])->middleware('throttle:20,1')->name('settings.commercial-policies.purchasing');
    Route::put('/settings/commercial-policies/section/{section}', [CommercialPolicyController::class, 'updateSection'])->whereIn('section', ['delivery', 'invoicing_modes'])->middleware('throttle:20,1')->name('settings.commercial-policies.section');
    Route::get('/return-policy', [ReturnPolicyController::class, 'edit'])->name('return-policy.edit');
    Route::put('/return-policy', [ReturnPolicyController::class, 'update'])->name('return-policy.update');
    Route::get('/organization-backups', [OrganizationBackupController::class, 'index'])->name('organization-backups.index');
    Route::put('/organization-backups/settings', [OrganizationBackupController::class, 'updateSettings'])->name('organization-backups.settings.update');
    Route::post('/organization-backups', [OrganizationBackupController::class, 'store'])->middleware('throttle:3,10')->name('organization-backups.store');
    Route::post('/organization-backups/validate', [OrganizationBackupController::class, 'validateUpload'])->middleware('throttle:10,10')->name('organization-backups.validate');
    Route::get('/organization-backups/google-drive/connect', [OrganizationBackupCloudController::class, 'connect'])
        ->middleware('throttle:6,1')->name('organization-backups.google-drive.connect');
    Route::get('/organization-backups/google-drive/callback', [OrganizationBackupCloudController::class, 'callback'])
        ->middleware('throttle:10,1')->name('organization-backups.google-drive.callback');
    Route::post('/organization-backups/google-drive/test', [OrganizationBackupCloudController::class, 'test'])
        ->middleware('throttle:6,1')->name('organization-backups.google-drive.test');
    Route::delete('/organization-backups/google-drive', [OrganizationBackupCloudController::class, 'disconnect'])->name('organization-backups.google-drive.disconnect');
    Route::post('/organization-backups/cloud-copies/{cloudCopy}/retry', [OrganizationBackupCloudController::class, 'retry'])->name('organization-backups.cloud-copies.retry');
    Route::post('/organization-backups/cloud-copies/{cloudCopy}/validate', [OrganizationBackupCloudController::class, 'validateCloudBackup'])->name('organization-backups.cloud-copies.validate');
    Route::post('/organization-backups/{organizationBackup}/copy/google-drive', [OrganizationBackupCloudController::class, 'copy'])->name('organization-backups.google-drive.copy');
    Route::post('/organization-backups/{organizationBackup}/validate', [OrganizationBackupController::class, 'validateHistory'])->name('organization-backups.history.validate');
    Route::get('/organization-backups/{organizationBackup}/download', [OrganizationBackupController::class, 'downloadHistory'])->name('organization-backups.history.download');
    Route::post('/organization-backups/restore', [OrganizationBackupController::class, 'restore'])
        ->middleware('throttle:3,10')
        ->name('organization-backups.restore');
    Route::get('/settings/data-reset', [OrganizationDataResetController::class, 'index'])
        ->name('settings.data-reset.index');
    Route::post('/settings/data-reset/preview', [OrganizationDataResetController::class, 'preview'])
        ->middleware('throttle:20,1')
        ->name('settings.data-reset.preview');
    Route::post('/settings/data-reset/execute', [OrganizationDataResetController::class, 'execute'])
        ->middleware('throttle:data-reset-execute')
        ->name('settings.data-reset.execute');
    // Selective cleanup (categories × records × date range); master data is never deletable here.
    Route::get('/settings/data-reset/records', [OrganizationDataResetController::class, 'records'])
        ->middleware('throttle:60,1')
        ->name('settings.data-reset.records');
    Route::post('/settings/data-reset/selective/preview', [OrganizationDataResetController::class, 'selectivePreview'])
        ->middleware('throttle:20,1')
        ->name('settings.data-reset.selective.preview');
    Route::post('/settings/data-reset/selective/execute', [OrganizationDataResetController::class, 'selectiveExecute'])
        ->middleware('throttle:data-reset-execute')
        ->name('settings.data-reset.selective.execute');
    // Inventory Integrity Center: read-only diagnostics and audited corrections (permissions checked per action).
    Route::prefix('/settings/maintenance/inventory-integrity')->name('settings.inventory-integrity.')
        ->controller(InventoryIntegrityController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/records', 'records')->middleware('throttle:60,1')->name('records');
            Route::post('/scan', 'scan')->middleware('throttle:10,1')->name('scan');
            Route::post('/preview', 'preview')->middleware('throttle:30,1')->name('preview');
            Route::post('/apply', 'apply')->middleware('throttle:10,1')->name('apply');
            Route::put('/schedule', 'schedule')->middleware('throttle:10,1')->name('schedule');
        });
    // Real (protected) vs declared test fiscal data — see FiscalDocumentProtection.
    Route::post('/settings/data-reset/fiscal-mode', [OrganizationDataResetController::class, 'fiscalMode'])
        ->middleware('throttle:10,1')
        ->name('settings.data-reset.fiscal-mode');
    Route::get('/settings/ai-mcp', [McpConnectionController::class, 'index'])->name('settings.ai-mcp.index');
    Route::put('/settings/ai-mcp/policy', [McpConnectionController::class, 'policy'])->middleware('fresh-auth:2')->name('settings.ai-mcp.policy');
    Route::post('/settings/ai-mcp/connections', [McpConnectionController::class, 'store'])->middleware('fresh-auth:2')->name('settings.ai-mcp.store');
    Route::put('/settings/ai-mcp/connections/{connection}', [McpConnectionController::class, 'update'])->name('settings.ai-mcp.update');
    Route::post('/settings/ai-mcp/connections/{connection}/rotate', [McpConnectionController::class, 'rotate'])->middleware('fresh-auth:2')->name('settings.ai-mcp.rotate');
    Route::delete('/settings/ai-mcp/connections/{connection}', [McpConnectionController::class, 'destroy'])->middleware('fresh-auth:2')->name('settings.ai-mcp.destroy');
    // MCP-6 OAuth consent (stateless token/discovery endpoints: routes/mcp-oauth.php).
    Route::get('/oauth/authorize', [McpOAuthAuthorizationController::class, 'show'])->middleware('throttle:30,1')->name('mcp.oauth.authorize');
    Route::post('/oauth/authorize/{requestId}/approve', [McpOAuthAuthorizationController::class, 'approve'])
        ->middleware(['fresh-auth:2', 'throttle:10,1'])->where('requestId', '[A-Za-z0-9]{40}')->name('mcp.oauth.approve');
    Route::post('/oauth/authorize/{requestId}/deny', [McpOAuthAuthorizationController::class, 'deny'])
        ->middleware('throttle:10,1')->where('requestId', '[A-Za-z0-9]{40}')->name('mcp.oauth.deny');
    Route::post('/email-settings/test', [OrganizationMailSettingController::class, 'test'])
        ->middleware('throttle:6,1')->name('email-settings.test');

    // Account Settings (V1) — the authenticated user's OWN profile, never
    // organization membership/role/permissions (those stay under
    // `/organizations/{organization}/users-access`). Sits in the same
    // middleware group as `/security` below, deliberately: both are personal
    // account pages, so they share the same verified-email + org-2FA-policy
    // gate rather than inventing a carve-out for one and not the other.
    Route::get('/account/profile', [ProfileController::class, 'edit'])->name('account.profile.edit');
    Route::patch('/account/profile', [ProfileController::class, 'update'])
        ->middleware('fresh-auth:email-change')->name('account.profile.update');
    Route::post('/account/password/initial', [PasswordController::class, 'storeInitial'])
        ->middleware('fresh-auth:1')->name('account.password.initial');
    Route::patch('/account/password', [PasswordController::class, 'update'])->name('account.password.update');

    // Account security (§E) — TOTP two-factor authentication. Enrollment
    // itself never requires `password.confirm` (setting 2FA up for the first
    // time from an already-authenticated session is the normal, expected
    // flow); disabling it or regenerating recovery codes does (§E8).
    Route::get('/security', [TwoFactorAuthenticationController::class, 'show'])->name('security.edit');
    Route::get('/security/sessions', [ActiveSessionController::class, 'index'])->name('security.sessions.index');
    Route::post('/two-factor-authentication', [TwoFactorAuthenticationController::class, 'store'])
        ->middleware(['fresh-auth:1', 'throttle:6,1'])->name('two-factor.enable');
    Route::post('/two-factor-authentication/confirm', [TwoFactorAuthenticationController::class, 'confirm'])
        ->middleware('throttle:6,1')->name('two-factor.confirm');
    // Password.confirm's automatic redirect-and-replay only really suits a
    // GET page view — these are JSON DELETE/POST mutations, so re-auth is
    // enforced directly in the controller (the submitted password is part of
    // THIS request) rather than a stale session timestamp from an earlier
    // unrelated page visit. password.confirm/ConfirmablePasswordController
    // stay in place as ready-made infra for a future GET-gated settings page
    // (change password/email) where the timestamp approach fits naturally.
    Route::delete('/two-factor-authentication', [TwoFactorAuthenticationController::class, 'destroy'])
        ->middleware(['fresh-auth:2', 'throttle:6,1'])->name('two-factor.disable');
    Route::post('/two-factor-recovery-codes', [TwoFactorAuthenticationController::class, 'regenerateRecoveryCodes'])
        ->middleware(['fresh-auth:2', 'throttle:6,1'])->name('two-factor.recovery-codes.regenerate');
    // §8 — active sessions (see ActiveSessionController's class doc).
    Route::delete('/security/sessions/{token}', [ActiveSessionController::class, 'destroy'])->name('security.sessions.destroy');
    Route::delete('/security/sessions', [ActiveSessionController::class, 'destroyOthers'])
        ->middleware('fresh-auth:1')->name('security.sessions.destroy-others');
    Route::delete('/security/trusted-devices/{device}', [TrustedTwoFactorDeviceController::class, 'destroy'])
        ->name('security.trusted-devices.destroy');
    Route::delete('/security/trusted-devices', [TrustedTwoFactorDeviceController::class, 'destroyAll'])
        ->middleware('fresh-auth:2')->name('security.trusted-devices.destroy-all');
    Route::get('/document-stamp', [OrganizationDocumentStampController::class, 'edit'])->name('document-stamp.edit');
    Route::post('/document-stamp', [OrganizationDocumentStampController::class, 'store'])->name('document-stamp.store');
    Route::delete('/document-stamp', [OrganizationDocumentStampController::class, 'destroy'])->name('document-stamp.destroy');
    Route::get('/document-stamp/image', [OrganizationDocumentStampController::class, 'image'])->name('document-stamp.image');
    Route::get('/document-stamp/preview', [OrganizationDocumentStampController::class, 'preview'])->name('document-stamp.preview');

    Route::prefix('promotions')->name('promotions.')->group(function () {
        Route::get('/', [PromotionController::class, 'index'])->name('index');
        Route::get('/create', [PromotionController::class, 'create'])->name('create');
        Route::get('/search', [PromotionController::class, 'search'])->name('search');
        Route::post('/', [PromotionController::class, 'store'])->name('store');
        Route::get('/{promotion}/edit', [PromotionController::class, 'edit'])->name('edit');
        Route::patch('/{promotion}', [PromotionController::class, 'update'])->name('update');
        Route::post('/{promotion}/duplicate', [PromotionController::class, 'duplicate'])->name('duplicate');
        Route::post('/{promotion}/activate', [PromotionController::class, 'activate'])->name('activate');
        Route::post('/{promotion}/pause', [PromotionController::class, 'pause'])->name('pause');
        Route::post('/{promotion}/archive', [PromotionController::class, 'archive'])->name('archive');
        Route::get('/{promotion}/preview', [PromotionController::class, 'preview'])->name('preview');
        Route::get('/{promotion}/preview/rows', [PromotionController::class, 'previewRows'])->name('preview.rows');
    });

    Route::prefix('pos')->name('pos.')->group(function () {
        Route::get('/', [PosController::class, 'index'])->name('index');
        Route::get('/products', [PosController::class, 'products'])->name('products.index');
        Route::get('/promotions', [PosController::class, 'promotions'])->name('promotions.index');
        Route::get('/customers', [PosController::class, 'customers'])->name('customers.index');
        Route::post('/customers', [PosController::class, 'storeCustomer'])->name('customers.store');
        Route::patch('/customers/{customer}', [PosController::class, 'updateCustomer'])->name('customers.update');
        Route::post('/drafts', [PosController::class, 'storeDraft'])->name('drafts.store');
        Route::patch('/drafts/{order}', [PosController::class, 'updateDraft'])->name('drafts.update');
        Route::post('/drafts/{order}/lines', [PosController::class, 'storeDraftLine'])->name('drafts.lines.store');
        Route::patch('/drafts/{order}/lines/{line}', [PosController::class, 'updateDraftLine'])->name('drafts.lines.update');
        Route::delete('/drafts/{order}/lines/{line}', [PosController::class, 'destroyDraftLine'])->name('drafts.lines.destroy');
        Route::post('/drafts/{order}/bonus-offers', [PosController::class, 'acceptBonusOffer'])->name('drafts.bonus-offers.accept');
        Route::post('/drafts/{order}/hold', [PosController::class, 'holdDraft'])->name('drafts.hold');
        Route::post('/drafts/{order}/resume', [PosController::class, 'resumeDraft'])->name('drafts.resume');
        Route::delete('/drafts/{order}', [PosController::class, 'destroyDraft'])->name('drafts.destroy');
        Route::post('/drafts/{order}/abandon', [PosController::class, 'abandonDraft'])->name('drafts.abandon');
        Route::post('/sales', [PosController::class, 'complete'])->name('sales.store');
        // UAT-FIX-03: read-only credit decision shown in the review step before the irreversible checkout.
        Route::post('/drafts/{order}/credit-preview', [PosController::class, 'creditPreview'])->middleware('throttle:60,1')->name('drafts.credit-preview');
        // F2 — supplier sourcing of cart shortages ("Articles à sourcer") and
        // hand-over of a fully sourced cart as a Sales Order Draft.
        Route::get('/drafts/{order}/lines/{line}/supplier-options', [PosController::class, 'supplierOptions'])->name('drafts.sourcing.supplier-options');
        Route::get('/drafts/{order}/lines/{line}/supplier-recommendations', [PosController::class, 'supplierRecommendations'])->name('drafts.sourcing.supplier-recommendations');
        Route::post('/drafts/{order}/lines/{line}/supplier-requests', [PosController::class, 'storeSupplierRequest'])->name('drafts.sourcing.store');
        Route::patch('/drafts/{order}/supplier-requests/{supplierRequest}', [PosController::class, 'recordSupplierRequest'])->name('drafts.sourcing.record');
        Route::post('/drafts/{order}/supplier-requests/{supplierRequest}/cancel', [PosController::class, 'cancelSupplierRequest'])->name('drafts.sourcing.cancel');
        Route::post('/drafts/{order}/convert', [PosController::class, 'convertDraft'])->name('drafts.convert');
    });
    Route::post('/context/organizations/{organizationId}', [TenantContextController::class, 'organization'])
        ->whereNumber('organizationId')
        ->name('context.organization');
    Route::post('/context/stores/{storeId}', [TenantContextController::class, 'store'])
        ->whereNumber('storeId')
        ->name('context.store');

    Route::post('/organizations', [OrganizationController::class, 'store'])->name('organizations.store');
    Route::get('/organizations/{organization}', [OrganizationController::class, 'show'])->name('organizations.show');
    Route::patch('/organizations/{organization}', [OrganizationController::class, 'update'])->name('organizations.update');
    Route::patch('/organizations/{organization}/settings', [OrganizationController::class, 'updateSettings'])
        ->name('organizations.settings.update');
    Route::delete('/organizations/{organization}', [OrganizationController::class, 'destroy'])->name('organizations.destroy');

    Route::get('/settings/stores', [StoreController::class, 'index'])->name('stores.index');
    Route::post('/stores', [StoreController::class, 'store'])->name('stores.store');
    Route::get('/stores/{store}', [StoreController::class, 'show'])->name('stores.show');
    Route::patch('/stores/{store}', [StoreController::class, 'update'])->name('stores.update');
    Route::patch('/stores/{store}/status', [StoreController::class, 'updateStatus'])->name('stores.status');
    Route::delete('/stores/{store}', [StoreController::class, 'destroy'])->name('stores.destroy');

    Route::get('/organizations/{organization}/users-access', UsersAccessController::class)
        ->name('users-access.index');

    Route::post('/organizations/{organization}/memberships', [OrganizationMembershipController::class, 'store'])
        ->name('organization-memberships.store');
    Route::patch('/organization-memberships/{membership}', [OrganizationMembershipController::class, 'update'])
        ->name('organization-memberships.update');
    Route::delete('/organization-memberships/{membership}', [OrganizationMembershipController::class, 'destroy'])
        ->name('organization-memberships.destroy');

    Route::post('/organizations/{organization}/invitations', [OrganizationInvitationController::class, 'store'])
        ->name('organization-invitations.store');
    Route::delete('/invitations/{invitation}', [OrganizationInvitationController::class, 'destroy'])
        ->name('invitations.destroy');

    Route::post('/stores/{store}/memberships', [StoreMembershipController::class, 'store'])
        ->name('store-memberships.store');
    Route::delete('/store-memberships/{storeMembership}', [StoreMembershipController::class, 'destroy'])
        ->name('store-memberships.destroy');

    Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
    Route::patch('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
    Route::put('/roles/{role}/permissions', [RoleController::class, 'permissions'])->name('roles.permissions.update');
    Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');

    Route::prefix('catalog')->name('catalog.')->group(function () {
        Route::get('/purchase-prices', [ProductCostController::class, 'index'])->name('product-costs.index');
        Route::get('/purchase-prices/export', [ProductCostController::class, 'export'])->name('product-costs.export');
        Route::patch('/purchase-prices/{variant}', [ProductCostController::class, 'update'])->whereNumber('variant')->name('product-costs.update');
        Route::post('/purchase-prices/import', [ProductCostController::class, 'storeImport'])->name('product-costs.imports.store');
        Route::get('/purchase-prices/imports/{productCostImport}', [ProductCostController::class, 'showImport'])->name('product-costs.imports.show');
        Route::post('/purchase-prices/imports/{productCostImport}/confirm', [ProductCostController::class, 'confirmImport'])->name('product-costs.imports.confirm');
        Route::get('/products', [ProductController::class, 'index'])->name('products.index');
        Route::get('/products/import', [ProductImportController::class, 'create'])->name('product-imports.create');
        Route::post('/products/import', [ProductImportController::class, 'store'])->name('product-imports.store');
        Route::get('/products/import/{productImport}', [ProductImportController::class, 'show'])->name('product-imports.show');
        Route::put('/products/import/{productImport}/preview', [ProductImportController::class, 'preview'])->name('product-imports.preview');
        Route::post('/products/import/{productImport}/confirm', [ProductImportController::class, 'confirm'])->name('product-imports.confirm');
        Route::get('/products/create', [ProductController::class, 'create'])->name('products.create');
        Route::post('/products', [ProductController::class, 'store'])->name('products.store');
        Route::get('/products/{product}', [ProductController::class, 'show'])->name('products.show');
        Route::get('/products/{product}/edit', [ProductController::class, 'edit'])->name('products.edit');
        Route::patch('/products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::patch('/products/{product}/archive', [ProductController::class, 'archive'])->name('products.archive');

        Route::post('/products/{product}/variants', [ProductVariantController::class, 'store'])->name('variants.store');
        Route::patch('/variants/{variant}', [ProductVariantController::class, 'update'])->name('variants.update');
        Route::patch('/variants/{variant}/archive', [ProductVariantController::class, 'archive'])->name('variants.archive');

        Route::get('/brands', [BrandController::class, 'index'])->name('brands.index');
        Route::post('/brands', [BrandController::class, 'store'])->name('brands.store');
        Route::patch('/brands/{brand}', [BrandController::class, 'update'])->name('brands.update');

        Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
        Route::patch('/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');

        Route::get('/units', [UnitOfMeasureController::class, 'index'])->name('units.index');
        Route::post('/units', [UnitOfMeasureController::class, 'store'])->name('units.store');
        Route::patch('/units/{unit}', [UnitOfMeasureController::class, 'update'])->name('units.update');

        Route::get('/tax-rates', [TaxRateController::class, 'index'])->name('tax-rates.index');
        Route::post('/tax-rates', [TaxRateController::class, 'store'])->name('tax-rates.store');
        Route::patch('/tax-rates/{taxRate}', [TaxRateController::class, 'update'])->name('tax-rates.update');

        // Reusable non-stock / external article library (no inventory footprint).
        Route::get('/non-stock-items', [NonStockItemController::class, 'index'])->name('non-stock-items.index');
        Route::get('/non-stock-items/export', [NonStockItemController::class, 'export'])->name('non-stock-items.export');
        Route::post('/non-stock-items', [NonStockItemController::class, 'store'])->name('non-stock-items.store');
        Route::patch('/non-stock-items/{nonStockItem}', [NonStockItemController::class, 'update'])->name('non-stock-items.update');
    });

    Route::prefix('inventory')->name('inventory.')->group(function () {
        Route::get('/stock', [InventoryStockController::class, 'index'])->name('stock.index');
        Route::post('/opening-stock', [InventoryStockController::class, 'opening'])->name('opening.store');
        Route::post('/adjustments', [InventoryStockController::class, 'adjustment'])->name('adjustments.store');
        Route::post('/adjustments/preview', [InventoryStockController::class, 'previewAdjustment'])->name('adjustments.preview');
        Route::post('/stock/low-stock-threshold', [InventoryStockController::class, 'updateLowStockThreshold'])->name('stock.low-stock-threshold');

        Route::get('/warehouses', [WarehouseController::class, 'index'])->name('warehouses.index');
        Route::post('/warehouses', [WarehouseController::class, 'store'])->name('warehouses.store');
        Route::patch('/warehouses/{warehouse}', [WarehouseController::class, 'update'])->name('warehouses.update');

        Route::get('/movements', [InventoryMovementController::class, 'index'])->name('movements.index');
        Route::get('/condition-ledger', [\App\Http\Controllers\Inventory\ConditionLedgerController::class, 'index'])->name('condition-ledger.index');
        // PUR-06: weighted-average valuation (live only).
        Route::get('/valuation', [\App\Http\Controllers\Inventory\InventoryValuationController::class, 'index'])->name('valuation.index');
        Route::get('/valuation/unvalued', [\App\Http\Controllers\Inventory\InventoryValuationController::class, 'unvalued'])->name('valuation.unvalued');
        Route::get('/valuation/entries', [\App\Http\Controllers\Inventory\InventoryValuationController::class, 'entries'])->name('valuation.entries');
        Route::get('/valuation/openings', [\App\Http\Controllers\Inventory\InventoryValuationController::class, 'openings'])->name('valuation.openings.index');
        Route::get('/valuation/openings/create', [\App\Http\Controllers\Inventory\InventoryValuationController::class, 'createOpening'])->name('valuation.openings.create');
        Route::post('/valuation/openings', [\App\Http\Controllers\Inventory\InventoryValuationController::class, 'storeOpening'])->name('valuation.openings.store');
        Route::get('/valuation/openings/{valuation}', [\App\Http\Controllers\Inventory\InventoryValuationController::class, 'showOpening'])->name('valuation.openings.show');
        Route::put('/valuation/openings/{valuation}', [\App\Http\Controllers\Inventory\InventoryValuationController::class, 'updateOpening'])->name('valuation.openings.update');
        Route::post('/valuation/openings/{valuation}/approve', [\App\Http\Controllers\Inventory\InventoryValuationController::class, 'approveOpening'])->name('valuation.openings.approve');
        Route::post('/valuation/openings/{valuation}/cancel', [\App\Http\Controllers\Inventory\InventoryValuationController::class, 'cancelOpening'])->name('valuation.openings.cancel');
        Route::post('/valuation/openings/{valuation}/reverse', [\App\Http\Controllers\Inventory\InventoryValuationController::class, 'reverseOpening'])->name('valuation.openings.reverse');

        // INV-02: inventory history, period reconciliation and period closings (live only).
        Route::prefix('history')->name('history.')->group(function () {
            Route::get('/as-of', [\App\Http\Controllers\Inventory\InventoryHistoryController::class, 'asOf'])->name('as-of');
            Route::get('/reconciliation', [\App\Http\Controllers\Inventory\InventoryHistoryController::class, 'reconciliation'])->name('reconciliation');
            Route::get('/comparison', [\App\Http\Controllers\Inventory\InventoryHistoryController::class, 'comparison'])->name('comparison');
            Route::get('/closures', [\App\Http\Controllers\Inventory\InventoryHistoryController::class, 'closures'])->name('closures.index');
            Route::get('/closures/{closure}', [\App\Http\Controllers\Inventory\InventoryHistoryController::class, 'showClosure'])->whereNumber('closure')->name('closures.show');
            Route::post('/closures', [\App\Http\Controllers\Inventory\InventoryHistoryController::class, 'storeClosure'])->middleware('throttle:10,1')->name('closures.store');
            Route::post('/closures/{closure}/reopen', [\App\Http\Controllers\Inventory\InventoryHistoryController::class, 'reopenClosure'])->whereNumber('closure')->middleware('throttle:10,1')->name('closures.reopen');
        });

        // INV-01: physical inventory count sessions (live only).
        Route::prefix('counts')->name('counts.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'index'])->name('index');
            Route::get('/create', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'store'])->middleware('throttle:30,1')->name('store');
            Route::get('/{session}', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'show'])->whereNumber('session')->name('show');
            Route::get('/{session}/edit', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'edit'])->whereNumber('session')->name('edit');
            Route::put('/{session}', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'update'])->whereNumber('session')->middleware('throttle:30,1')->name('update');
            Route::post('/{session}/start', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'start'])->whereNumber('session')->middleware('throttle:30,1')->name('start');
            // Counting with a barcode scanner: a higher limit than the other mutations.
            Route::post('/{session}/entries', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'storeEntry'])->whereNumber('session')->middleware('throttle:120,1')->name('entries.store');
            Route::post('/{session}/entries/{entry}/void', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'voidEntry'])->whereNumber(['session', 'entry'])->middleware('throttle:60,1')->name('entries.void');
            Route::post('/{session}/found', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'addFound'])->whereNumber('session')->middleware('throttle:60,1')->name('found.store');
            Route::post('/{session}/submit', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'submit'])->whereNumber('session')->middleware('throttle:30,1')->name('submit');
            Route::post('/{session}/recount', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'recount'])->whereNumber('session')->middleware('throttle:30,1')->name('recount');
            Route::post('/{session}/approve', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'approve'])->whereNumber('session')->middleware('throttle:30,1')->name('approve');
            Route::post('/{session}/post', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'post'])->whereNumber('session')->middleware('throttle:30,1')->name('post');
            Route::post('/{session}/cancel', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'cancel'])->whereNumber('session')->middleware('throttle:30,1')->name('cancel');
            Route::post('/{session}/close', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'close'])->whereNumber('session')->middleware('throttle:30,1')->name('close');
            Route::get('/{session}/archive', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'archive'])->whereNumber('session')->middleware('throttle:30,1')->name('archive');
            Route::get('/{session}/sheet/{format}', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'sheet'])->whereNumber('session')->whereIn('format', ['pdf', 'xlsx'])->middleware('throttle:30,1')->name('sheet');
            Route::get('/{session}/variance/{format}', [\App\Http\Controllers\Inventory\InventoryCountController::class, 'variance'])->whereNumber('session')->whereIn('format', ['pdf', 'xlsx'])->middleware('throttle:30,1')->name('variance');
        });

        Route::get('/transfers', [StockTransferController::class, 'index'])->name('transfers.index');
        Route::get('/transfers/create', [StockTransferController::class, 'create'])->name('transfers.create');
        Route::post('/transfers', [StockTransferController::class, 'store'])->name('transfers.store');
        // Read-only outcome lookup by client_operation_id (resolves an ambiguous submit without re-posting).
        Route::get('/transfers/operations/{operationId}', [StockTransferController::class, 'operation'])->whereUuid('operationId')->name('transfers.operation');
        Route::get('/transfers/{transfer}', [StockTransferController::class, 'show'])->name('transfers.show');

        // Internal transfer REQUESTS (logistics lifecycle: requested → preparing
        // → shipped → received). Distinct from the completed movements above.
        Route::get('/transfer-requests', [TransferRequestController::class, 'index'])->name('transfer-requests.index');
        Route::post('/transfer-requests/replenish', [TransferRequestController::class, 'replenish'])->name('transfer-requests.replenish');
        Route::get('/transfer-requests/create', [TransferRequestController::class, 'create'])->name('transfer-requests.create');
        Route::post('/transfer-requests', [TransferRequestController::class, 'store'])->name('transfer-requests.store');
        Route::get('/transfer-requests/{transferRequest}', [TransferRequestController::class, 'show'])->name('transfer-requests.show');
        Route::get('/transfer-requests/{transferRequest}/edit', [TransferRequestController::class, 'edit'])->name('transfer-requests.edit');
        Route::put('/transfer-requests/{transferRequest}/lines', [TransferRequestController::class, 'updateLines'])->name('transfer-requests.lines');
        Route::post('/transfer-requests/{transferRequest}/restore', [TransferRequestController::class, 'restore'])->name('transfer-requests.restore');
        Route::post('/transfer-requests/{transferRequest}/prepare', [TransferRequestController::class, 'prepare'])->name('transfer-requests.prepare');
        Route::patch('/transfer-requests/{transferRequest}/driver', [TransferRequestController::class, 'assignDriver'])->name('transfer-requests.driver');
        Route::post('/transfer-requests/{transferRequest}/ship', [TransferRequestController::class, 'ship'])->name('transfer-requests.ship');
        Route::post('/transfer-requests/{transferRequest}/receive', [TransferRequestController::class, 'receive'])->name('transfer-requests.receive');
        Route::post('/transfer-requests/{transferRequest}/cancel', [TransferRequestController::class, 'cancel'])->name('transfer-requests.cancel');
        Route::get('/transfer-requests/{transferRequest}/bon', [TransferRequestController::class, 'bon'])->name('transfer-requests.bon');
        Route::get('/transfer-requests/{transferRequest}/bon/download', [TransferRequestController::class, 'bonDownload'])->name('transfer-requests.bon.download');
        Route::get('/transfer-requests/{transferRequest}/bon/preview', [TransferRequestController::class, 'bonPreview'])->name('transfer-requests.bon.preview');

        Route::patch('/warehouses/{warehouse}/replenishment', [WarehouseReplenishmentController::class, 'update'])->name('warehouses.replenishment.update');

        Route::post('/reservations', [InventoryReservationController::class, 'store'])->name('reservations.store');
        Route::post('/reservations/{reservation}/release', [InventoryReservationController::class, 'release'])->name('reservations.release');
        Route::post('/reservations/{reservation}/consume', [InventoryReservationController::class, 'consume'])->name('reservations.consume');
    });

    Route::prefix('integrations')->name('integrations.')->group(function () {
        Route::get('/woocommerce', [WooCommerceIntegrationController::class, 'index'])->name('woocommerce.index');
        Route::post('/woocommerce', [WooCommerceIntegrationController::class, 'store'])
            ->middleware('throttle:6,1')->name('woocommerce.store');
        Route::patch('/woocommerce/{integration}', [WooCommerceIntegrationController::class, 'update'])
            ->middleware('throttle:6,1')->name('woocommerce.update');
        Route::post('/woocommerce/{integration}/test', [WooCommerceIntegrationController::class, 'test'])
            ->middleware('throttle:6,1')->name('woocommerce.test');
        Route::post('/woocommerce/{integration}/sync', [WooCommerceIntegrationController::class, 'sync'])
            ->middleware('throttle:3,10')->name('woocommerce.sync');
        Route::get('/woocommerce/{integration}/status', [WooCommerceIntegrationController::class, 'runStatus'])->name('woocommerce.status');

        // Manual Woo stock bridge — operator checklist (Part A). No automatic
        // WooCommerce write-back: the operator updates the website by hand and
        // ticks the task off here.
        Route::get('/woocommerce/stock-tasks', [WooCommerceStockTaskController::class, 'index'])->name('woocommerce.stock-tasks.index');
        Route::post('/woocommerce/stock-tasks/{task}/complete', [WooCommerceStockTaskController::class, 'complete'])->name('woocommerce.stock-tasks.complete');
    });

    Route::get('/financial-accounts', [FinancialAccountController::class, 'index'])->name('financial-accounts.index');
    Route::post('/financial-accounts', [FinancialAccountController::class, 'store'])->name('financial-accounts.store');
    Route::patch('/financial-accounts/{financialAccount}', [FinancialAccountController::class, 'update'])->name('financial-accounts.update');
    Route::put('/financial-accounts/{financialAccount}/opening-position', [FinancialAccountController::class, 'openingPosition'])->name('financial-accounts.opening-position');
    Route::get('/financial-accounts/{financialAccount}/movements', [FinancialAccountMovementController::class, 'index'])->name('financial-accounts.movements');
    Route::get('/financial-accounts/{financialAccount}/movements/export/{format}', [FinancialAccountMovementController::class, 'export'])
        ->whereIn('format', ['csv', 'xlsx'])->middleware('throttle:10,1')->name('financial-accounts.movements.export');

    Route::prefix('payments')->name('payments.')->group(function () {
        Route::get('/', [PaymentController::class, 'index'])->name('index');
        Route::get('/{payment}', [PaymentController::class, 'show'])->name('show');
        Route::post('/{payment}/reverse', [PaymentController::class, 'reverse'])->name('reverse');
        Route::post('/{payment}/correct', [PaymentController::class, 'correct'])->middleware('throttle:30,1')->name('correct');
    });

    Route::get('/invoices', [InvoiceController::class, 'index'])->name('invoices.index');
    Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
    Route::get('/invoices/{invoice}/print', [DocumentRenderingController::class, 'printInvoice'])->name('invoices.print');
    Route::get('/invoices/{invoice}/pdf', [DocumentRenderingController::class, 'invoicePdf'])->name('invoices.pdf');
    Route::get('/invoices/{invoice}/download', [DocumentRenderingController::class, 'downloadInvoice'])->name('invoices.download');
    Route::post('/invoices/{invoice}/email', [DocumentEmailController::class, 'invoice'])->name('invoices.email');
    Route::post('/invoices/{invoice}/stamp', [DocumentStampController::class, 'invoice'])->name('invoices.stamp');
    Route::patch('/invoices/{invoice}', [InvoiceController::class, 'update'])->name('invoices.update');
    Route::post('/invoices/{invoice}/issue', [InvoiceController::class, 'issue'])->name('invoices.issue');
    Route::post('/invoices/{invoice}/cancel', [InvoiceController::class, 'cancel'])->name('invoices.cancel');
    Route::post('/invoices/{invoice}/corrections', [InvoiceController::class, 'correct'])->name('invoices.corrections.store');
    // CP-04/05: consolidated invoices of one customer and invoice-level settlement of partial / consolidated invoices.
    Route::get('/customers/{customer}/consolidated-invoice', [SourcedInvoiceController::class, 'createConsolidated'])->name('invoices.consolidated.create');
    Route::post('/customers/{customer}/consolidated-invoice', [SourcedInvoiceController::class, 'storeConsolidated'])->middleware('throttle:30,1')->name('invoices.consolidated.store');
    Route::post('/invoices/{invoice}/settlements', [SourcedInvoiceController::class, 'assignSettlement'])->middleware('throttle:30,1')->name('invoices.settlements.store');
    Route::get('/credit-notes/{creditNote}', [CreditNoteController::class, 'show'])->name('credit-notes.show');
    Route::get('/credit-notes/{creditNote}/print', [CreditNoteController::class, 'print'])->name('credit-notes.print');
    Route::get('/credit-notes/{creditNote}/pdf', [CreditNoteController::class, 'pdf'])->name('credit-notes.pdf');

    // Legacy URLs are retained so old clients fail closed with 403. The
    // `editLines` policy permanently disables direct Invoice line mutation;
    // commercial changes now originate from the SalesOrder correction flow.
    Route::get('/invoices/{invoice}/correction-lines/search', [InvoiceCorrectionLineController::class, 'search'])->name('invoices.correction-lines.search');
    Route::post('/invoices/{invoice}/correction-lines', [InvoiceCorrectionLineController::class, 'store'])->name('invoices.correction-lines.store');
    Route::patch('/invoices/{invoice}/correction-lines/{line}', [InvoiceCorrectionLineController::class, 'update'])->name('invoices.correction-lines.update');
    Route::delete('/invoices/{invoice}/correction-lines/{line}', [InvoiceCorrectionLineController::class, 'destroy'])->name('invoices.correction-lines.destroy');

    // Quotations / Devis — commercial proposals. Zero Inventory / Finance impact.
    Route::get('/quotations', [QuotationController::class, 'index'])->name('quotations.index');
    Route::get('/quotations/create', [QuotationController::class, 'create'])->name('quotations.create');
    Route::get('/quotations/customer-search', [QuotationController::class, 'customerSearch'])->name('quotations.customer-search');
    Route::post('/quotations/customers', [QuotationController::class, 'storeCustomer'])->name('quotations.customers.store');
    Route::post('/quotations', [QuotationController::class, 'store'])->name('quotations.store');
    Route::get('/quotations/{quotation}', [QuotationController::class, 'show'])->name('quotations.show');
    Route::get('/quotations/{quotation}/print', [QuotationRenderingController::class, 'print'])->name('quotations.print');
    Route::get('/quotations/{quotation}/pdf', [QuotationRenderingController::class, 'pdf'])->name('quotations.pdf');
    Route::get('/quotations/{quotation}/download', [QuotationRenderingController::class, 'download'])->name('quotations.download');
    Route::get('/quotations/{quotation}/search', [QuotationController::class, 'search'])->name('quotations.search');
    Route::patch('/quotations/{quotation}', [QuotationController::class, 'update'])->name('quotations.update');
    Route::post('/quotations/{quotation}/issue', [QuotationController::class, 'issue'])->name('quotations.issue');
    Route::post('/quotations/{quotation}/accept', [QuotationController::class, 'accept'])->name('quotations.accept');
    Route::post('/quotations/{quotation}/reject', [QuotationController::class, 'reject'])->name('quotations.reject');
    Route::post('/quotations/{quotation}/duplicate', [QuotationController::class, 'duplicate'])->name('quotations.duplicate');
    Route::post('/quotations/{quotation}/revise', [QuotationController::class, 'revise'])->name('quotations.revise');
    Route::post('/quotations/{quotation}/email', [QuotationEmailController::class, 'send'])->name('quotations.email');
    Route::post('/quotations/{quotation}/stamp', [DocumentStampController::class, 'quotation'])->name('quotations.stamp');
    Route::post('/quotations/{quotation}/conversion', [QuotationConversionController::class, 'store'])->name('quotations.conversion.store');
    Route::post('/quotations/{quotation}/lines', [QuotationLineController::class, 'store'])->name('quotations.lines.store');
    Route::patch('/quotations/{quotation}/lines/{line}', [QuotationLineController::class, 'update'])->name('quotations.lines.update');
    Route::delete('/quotations/{quotation}/lines/{line}', [QuotationLineController::class, 'destroy'])->name('quotations.lines.destroy');
    // Internal supplier availability tracking (never on the customer document).
    Route::get('/quotations/{quotation}/lines/{line}/supplier-options', [QuotationSourcingController::class, 'supplierOptions'])->name('quotations.sourcing.supplier-options');
    Route::get('/quotations/{quotation}/lines/{line}/supplier-recommendations', [QuotationSourcingController::class, 'recommendations'])->name('quotations.sourcing.supplier-recommendations');
    Route::post('/quotations/{quotation}/lines/{line}/supplier-requests', [QuotationSourcingController::class, 'store'])->name('quotations.sourcing.store');
    Route::patch('/quotations/{quotation}/supplier-requests/{supplierRequest}', [QuotationSourcingController::class, 'record'])->name('quotations.sourcing.record');
    Route::post('/quotations/{quotation}/supplier-requests/{supplierRequest}/cancel', [QuotationSourcingController::class, 'cancel'])->name('quotations.sourcing.cancel');

    Route::get('/delivery-notes', [DeliveryNoteController::class, 'index'])->name('delivery-notes.index');
    Route::get('/delivery-notes/{deliveryNote}', [DeliveryNoteController::class, 'show'])->name('delivery-notes.show');
    Route::get('/delivery-notes/{deliveryNote}/print', [DocumentRenderingController::class, 'printDeliveryNote'])->name('delivery-notes.print');
    Route::get('/delivery-notes/{deliveryNote}/pdf', [DocumentRenderingController::class, 'deliveryNotePdf'])->name('delivery-notes.pdf');
    Route::get('/delivery-notes/{deliveryNote}/download', [DocumentRenderingController::class, 'downloadDeliveryNote'])->name('delivery-notes.download');
    Route::post('/delivery-notes/{deliveryNote}/email', [DocumentEmailController::class, 'deliveryNote'])->name('delivery-notes.email');
    Route::patch('/delivery-notes/{deliveryNote}', [DeliveryNoteController::class, 'update'])->name('delivery-notes.update');
    Route::post('/delivery-notes/{deliveryNote}/issue', [DeliveryNoteController::class, 'issue'])->name('delivery-notes.issue');
    Route::post('/delivery-notes/{deliveryNote}/cancel', [DeliveryNoteController::class, 'cancel'])->name('delivery-notes.cancel');

    Route::prefix('sales')->name('sales.')->group(function () {
        Route::get('/returns', [CustomerReturnController::class, 'index'])->name('returns.index');
        Route::get('/returns/search', [CustomerReturnController::class, 'search'])->name('returns.search');
        Route::get('/returns/{customerReturn}', [CustomerReturnController::class, 'show'])->name('returns.show');
        Route::post('/returns/{customerReturn}/receive', [CustomerReturnController::class, 'receive'])->name('returns.receive');
        Route::post('/returns/{customerReturn}/cancel', [CustomerReturnController::class, 'cancel'])->name('returns.cancel');
        Route::post('/returns/{customerReturn}/refunds', [CustomerReturnController::class, 'refund'])->name('returns.refunds.store');
        Route::post('/returns/{customerReturn}/financials', [CustomerReturnController::class, 'processFinancials'])->name('returns.financials.store');
        Route::post('/returns/{customerReturn}/lines/{line}/inspect', [CustomerReturnController::class, 'inspect'])->whereNumber('line')->middleware('throttle:30,1')->name('returns.lines.inspect');
        Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('/customers/create', [CustomerController::class, 'create'])->name('customers.create');
        Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
        Route::get('/customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');
        Route::get('/customers/{customer}/edit', [CustomerController::class, 'edit'])->name('customers.edit');
        Route::patch('/customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');

        Route::get('/orders', [SalesOrderController::class, 'index'])->name('orders.index');
        // Manual order creation is intentionally not exposed in the UI — Sales Orders
        // originate from the POS. `store` is retained for internal/admin/test use.
        Route::post('/orders', [SalesOrderController::class, 'store'])->name('orders.store');
        Route::get('/orders/{order}', [SalesOrderController::class, 'show'])->name('orders.show');
        Route::get('/orders/{order}/edit', [SalesOrderController::class, 'edit'])->name('orders.edit');
        Route::get('/orders/{order}/line-search', [SalesOrderController::class, 'lineSearch'])->name('orders.line-search');
        Route::get('/orders/{order}/customer-search', [SalesOrderController::class, 'customerSearch'])->name('orders.customer-search');
        Route::get('/orders/{order}/customer-assignment/customers', [SalesOrderCustomerController::class, 'search'])->name('orders.customer-assignment.search');
        Route::post('/orders/{order}/customer-assignment', [SalesOrderCustomerController::class, 'store'])->middleware('throttle:30,1')->name('orders.customer-assignment.store');
        Route::patch('/orders/{order}', [SalesOrderController::class, 'update'])->name('orders.update');
        Route::patch('/orders/{order}/salesperson', [SalesOrderController::class, 'reassignSalesperson'])->name('orders.salesperson.update');
        Route::post('/orders/{order}/lines', [SalesOrderLineController::class, 'store'])->name('orders.lines.store');
        Route::patch('/orders/{order}/lines/{lineId}', [SalesOrderLineController::class, 'update'])->whereNumber('lineId')->name('orders.lines.update');
        Route::delete('/orders/{order}/lines/{lineId}', [SalesOrderLineController::class, 'destroy'])->whereNumber('lineId')->name('orders.lines.destroy');
        Route::post('/orders/{order}/confirm', [SalesOrderLifecycleController::class, 'confirm'])->name('orders.confirm');
        Route::post('/orders/{order}/corrections', [SalesOrderController::class, 'correct'])->name('orders.corrections.store');
        Route::get('/orders/{order}/completion', [PosOrderCompletionController::class, 'create'])->name('orders.completion.create');
        Route::get('/orders/{order}/completion/search', [PosOrderCompletionController::class, 'search'])->name('orders.completion.search');
        Route::post('/orders/{order}/completion', [PosOrderCompletionController::class, 'store'])->name('orders.completion.store');
        Route::get('/orders/{order}/exchanges/create', [CustomerExchangeController::class, 'create'])->name('orders.exchanges.create');
        Route::get('/orders/{order}/exchanges/search', [CustomerExchangeController::class, 'search'])->name('orders.exchanges.search');
        Route::post('/orders/{order}/exchanges/simulate', [CustomerExchangeController::class, 'simulate'])->name('orders.exchanges.simulate');
        Route::post('/orders/{order}/exchanges', [CustomerExchangeController::class, 'store'])->name('orders.exchanges.store');
        Route::get('/exchanges', [CustomerExchangeController::class, 'index'])->name('exchanges.index');
        Route::get('/exchanges/{exchange}', [CustomerExchangeController::class, 'show'])->name('exchanges.show');
        Route::post('/exchanges/{exchange}/receive', [CustomerExchangeController::class, 'receive'])->name('exchanges.receive');
        Route::post('/exchanges/{exchange}/fulfill', [CustomerExchangeController::class, 'fulfill'])->name('exchanges.fulfill');
        Route::post('/exchanges/{exchange}/payments', [CustomerExchangeController::class, 'pay'])->name('exchanges.payments.store');
        Route::post('/exchanges/{exchange}/refunds', [CustomerExchangeController::class, 'refund'])->name('exchanges.refunds.store');
        Route::post('/exchanges/{exchange}/cancel', [CustomerExchangeController::class, 'cancel'])->name('exchanges.cancel');
        Route::post('/exchanges/{exchange}/close', [CustomerExchangeController::class, 'close'])->name('exchanges.close');
        Route::post('/orders/{order}/cancel', [SalesOrderLifecycleController::class, 'cancel'])->name('orders.cancel');
        // Hard delete of a CANCELLED, never-confirmed POS draft with no commercial history (else 422).
        Route::delete('/orders/{order}', [SalesOrderLifecycleController::class, 'destroyCancelledPosDraft'])->name('orders.destroy');
        Route::post('/orders/{order}/fulfill', [SalesOrderLifecycleController::class, 'fulfill'])->name('orders.fulfill');
        // Expédition & Livraison (F1.1): shipments of a confirmed order. Canonical rules live in App\Actions\Fulfillment.
        Route::prefix('/orders/{order}/fulfillments')->name('orders.fulfillments.')->group(function () {
            Route::get('/carrier-options', [FulfillmentController::class, 'carrierOptions'])->name('carrier-options');
            Route::post('/preparation', [FulfillmentController::class, 'startPreparation'])->name('preparation');
            Route::post('/hand-to-carrier', [FulfillmentController::class, 'handNewToCarrier'])->name('hand-to-carrier');
            Route::post('/{fulfillment}/ready', [FulfillmentController::class, 'markReady'])->name('ready');
            Route::post('/{fulfillment}/hand-to-carrier', [FulfillmentController::class, 'handReadyToCarrier'])->name('hand-ready-to-carrier');
            Route::post('/{fulfillment}/in-transit', [FulfillmentController::class, 'markInTransit'])->name('in-transit');
            Route::post('/{fulfillment}/delivered', [FulfillmentController::class, 'markDelivered'])->name('delivered');
            Route::post('/{fulfillment}/close', [FulfillmentController::class, 'close'])->name('close');
            Route::post('/{fulfillment}/cancel', [FulfillmentController::class, 'cancel'])->name('cancel');
            Route::patch('/{fulfillment}', [FulfillmentController::class, 'update'])->name('update');
            Route::post('/{fulfillment}/attachments', [FulfillmentController::class, 'attach'])->name('attachments.store');
            Route::get('/{fulfillment}/attachments/{attachment}', [FulfillmentController::class, 'showAttachment'])->name('attachments.show');
            Route::delete('/{fulfillment}/attachments/{attachment}', [FulfillmentController::class, 'removeAttachment'])->name('attachments.destroy');
            // F1.2 "Partager au client" (email / WhatsApp click-to-chat); logistics only.
            Route::get('/{fulfillment}/share', [FulfillmentController::class, 'sharePreview'])->name('share.preview');
            Route::post('/{fulfillment}/share', [FulfillmentController::class, 'share'])->name('share');
        });
        Route::get('/orders/{order}/returns/create', [CustomerReturnController::class, 'create'])->name('orders.returns.create');
        Route::post('/orders/{order}/returns', [CustomerReturnController::class, 'store'])->name('orders.returns.store');
        Route::post('/orders/{order}/payments', [PaymentController::class, 'store'])->name('orders.payments.store');
        Route::post('/orders/{order}/invoices', [InvoiceController::class, 'store'])->name('orders.invoices.store');
        Route::post('/orders/{order}/partial-invoices', [SourcedInvoiceController::class, 'storeForOrder'])->middleware('throttle:30,1')->name('orders.partial-invoices.store');
        Route::post('/orders/{order}/delivery-notes', [DeliveryNoteController::class, 'store'])->name('orders.delivery-notes.store');
        // Raise a supplier special-order for one under-covered catalogue line.
        Route::post('/orders/{order}/procurements', [ProcurementController::class, 'store'])->name('orders.procurements.store');
        // "Créer la commande fournisseur": a supplier purchase order from the order's open requirements.
        Route::post('/orders/{order}/purchase-orders', [PurchaseOrderController::class, 'storeFromSalesOrder'])->name('orders.purchase-orders.store');
        // Flag a Custom (not-yet-catalogued) line as an "Article hors stock" to source/create.
        Route::post('/orders/{order}/out-of-stock-articles', [OutOfStockArticleController::class, 'store'])->name('orders.out-of-stock-articles.store');
    });

    // Achats — supplier procurement / special orders. Distinct domain from the
    // internal warehouse Transfer Requests above.
    Route::prefix('procurement')->name('procurement.')->group(function () {
        Route::get('/', [ProcurementController::class, 'index'])->name('index');
        // Pre-sale supplier availability checks raised from Devis or POS carts
        // (one inbox; Devis mutations reuse the quotations.sourcing.* routes).
        Route::get('/supplier-requests', [QuotationSupplierRequestController::class, 'index'])->name('supplier-requests.index');
        // POS-cart-origin requests answered from the inbox (Devis rows keep the quotations.sourcing.* routes).
        Route::patch('/supplier-requests/{supplierRequest}', [QuotationSupplierRequestController::class, 'record'])->name('supplier-requests.record');
        Route::post('/supplier-requests/{supplierRequest}/cancel', [QuotationSupplierRequestController::class, 'cancel'])->name('supplier-requests.cancel');
        Route::get('/purchase-orders', [PurchaseOrderController::class, 'index'])->name('purchase-orders.index');
        // PUR-03 T05: replenishment rules, proposals and purchase requests (live-only).
        Route::get('/replenishment', [ReplenishmentController::class, 'index'])->name('replenishment.index');
        Route::post('/replenishment/rules', [ReplenishmentController::class, 'storeRule'])->middleware('throttle:60,1')->name('replenishment.rules.store');
        Route::put('/replenishment/rules/{rule}', [ReplenishmentController::class, 'updateRule'])->whereNumber('rule')->middleware('throttle:60,1')->name('replenishment.rules.update');
        Route::delete('/replenishment/rules/{rule}', [ReplenishmentController::class, 'destroyRule'])->whereNumber('rule')->middleware('throttle:60,1')->name('replenishment.rules.destroy');
        Route::get('/purchase-requests', [ReplenishmentController::class, 'requests'])->name('purchase-requests.index');
        Route::post('/purchase-requests', [ReplenishmentController::class, 'storeRequest'])->middleware('throttle:30,1')->name('purchase-requests.store');
        Route::get('/purchase-requests/{purchaseRequest}', [ReplenishmentController::class, 'showRequest'])->whereNumber('purchaseRequest')->name('purchase-requests.show');
        Route::post('/purchase-requests/{purchaseRequest}/convert', [ReplenishmentController::class, 'convertRequest'])->whereNumber('purchaseRequest')->middleware('throttle:30,1')->name('purchase-requests.convert');
        Route::post('/purchase-requests/{purchaseRequest}/cancel', [ReplenishmentController::class, 'cancelRequest'])->whereNumber('purchaseRequest')->middleware('throttle:30,1')->name('purchase-requests.cancel');
        // PUR-03 T02: independent (stock / new product) draft purchase orders.
        Route::get('/purchase-orders/create', [PurchaseOrderController::class, 'create'])->name('purchase-orders.create');
        Route::post('/purchase-orders', [PurchaseOrderController::class, 'store'])->middleware('throttle:30,1')->name('purchase-orders.store');
        Route::get('/purchase-orders/variant-search', [PurchaseOrderController::class, 'variantSearch'])->middleware('throttle:60,1')->name('purchase-orders.variant-search');
        Route::post('/purchase-orders/new-product', [PurchaseOrderController::class, 'newProduct'])->middleware('throttle:30,1')->name('purchase-orders.new-product');
        Route::get('/purchase-orders/{purchaseOrder}/edit', [PurchaseOrderController::class, 'edit'])->whereNumber('purchaseOrder')->name('purchase-orders.edit');
        Route::put('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'update'])->whereNumber('purchaseOrder')->middleware('throttle:30,1')->name('purchase-orders.update');
        Route::get('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'show'])->whereNumber('purchaseOrder')->name('purchase-orders.show');
        Route::post('/purchase-orders/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel'])->whereNumber('purchaseOrder')->name('purchase-orders.cancel');
        // PUR-03 T03: submit / approve / reject.
        Route::post('/purchase-orders/{purchaseOrder}/submit', [PurchaseOrderController::class, 'submit'])->whereNumber('purchaseOrder')->middleware('throttle:30,1')->name('purchase-orders.submit');
        Route::post('/purchase-orders/{purchaseOrder}/approve', [PurchaseOrderController::class, 'approve'])->whereNumber('purchaseOrder')->middleware('throttle:30,1')->name('purchase-orders.approve');
        Route::post('/purchase-orders/{purchaseOrder}/reject', [PurchaseOrderController::class, 'reject'])->whereNumber('purchaseOrder')->middleware('throttle:30,1')->name('purchase-orders.reject');
        Route::post('/purchase-orders/{purchaseOrder}/lines/{line}/receive', [PurchaseOrderController::class, 'receive'])->whereNumber(['purchaseOrder', 'line'])->name('purchase-orders.lines.receive');
        Route::post('/purchase-orders/{purchaseOrder}/goods-receipts', [\App\Http\Controllers\Procurement\GoodsReceiptController::class, 'store'])->whereNumber('purchaseOrder')->name('purchase-orders.goods-receipts.store');
        Route::get('/goods-receipts/{goodsReceipt}', [\App\Http\Controllers\Procurement\GoodsReceiptController::class, 'show'])->whereNumber('goodsReceipt')->name('goods-receipts.show');
        Route::get('/goods-receipts/{goodsReceipt}/pdf', [\App\Http\Controllers\Procurement\GoodsReceiptController::class, 'pdf'])->whereNumber('goodsReceipt')->middleware('throttle:30,1')->name('goods-receipts.pdf');
        Route::post('/goods-receipts/{goodsReceipt}/reverse', [\App\Http\Controllers\Procurement\GoodsReceiptController::class, 'reverse'])->whereNumber('goodsReceipt')->name('goods-receipts.reverse');
        Route::post('/goods-receipts/{goodsReceipt}/lines/{line}/quarantine', [\App\Http\Controllers\Procurement\GoodsReceiptController::class, 'resolveQuarantine'])->whereNumber(['goodsReceipt', 'line'])->name('goods-receipts.lines.quarantine');
        // PUR-07: supplier returns (RF-). Live only (controller middleware; not in the Test Mode allowlist).
        Route::get('/supplier-returns', [\App\Http\Controllers\Procurement\SupplierReturnController::class, 'index'])->name('supplier-returns.index');
        Route::get('/supplier-returns/create', [\App\Http\Controllers\Procurement\SupplierReturnController::class, 'create'])->name('supplier-returns.create');
        Route::post('/supplier-returns', [\App\Http\Controllers\Procurement\SupplierReturnController::class, 'store'])->middleware('throttle:30,1')->name('supplier-returns.store');
        Route::get('/supplier-returns/{supplierReturn}', [\App\Http\Controllers\Procurement\SupplierReturnController::class, 'show'])->whereNumber('supplierReturn')->name('supplier-returns.show');
        Route::get('/supplier-returns/{supplierReturn}/edit', [\App\Http\Controllers\Procurement\SupplierReturnController::class, 'edit'])->whereNumber('supplierReturn')->name('supplier-returns.edit');
        Route::put('/supplier-returns/{supplierReturn}', [\App\Http\Controllers\Procurement\SupplierReturnController::class, 'update'])->whereNumber('supplierReturn')->middleware('throttle:30,1')->name('supplier-returns.update');
        Route::post('/supplier-returns/{supplierReturn}/ship', [\App\Http\Controllers\Procurement\SupplierReturnController::class, 'ship'])->whereNumber('supplierReturn')->middleware('throttle:30,1')->name('supplier-returns.ship');
        Route::post('/supplier-returns/{supplierReturn}/cancel', [\App\Http\Controllers\Procurement\SupplierReturnController::class, 'cancel'])->whereNumber('supplierReturn')->middleware('throttle:30,1')->name('supplier-returns.cancel');
        Route::get('/supplier-returns/{supplierReturn}/pdf', [\App\Http\Controllers\Procurement\SupplierReturnController::class, 'pdf'])->whereNumber('supplierReturn')->middleware('throttle:30,1')->name('supplier-returns.pdf');
        Route::post('/purchase-orders/{purchaseOrder}/lines/{line}/substitutions', [\App\Http\Controllers\Procurement\PurchaseSubstitutionController::class, 'store'])->whereNumber(['purchaseOrder', 'line'])->name('purchase-orders.lines.substitutions.store');
        Route::post('/purchase-substitutions/{substitution}/approve', [\App\Http\Controllers\Procurement\PurchaseSubstitutionController::class, 'approve'])->whereNumber('substitution')->name('purchase-substitutions.approve');
        Route::post('/purchase-substitutions/{substitution}/reject', [\App\Http\Controllers\Procurement\PurchaseSubstitutionController::class, 'reject'])->whereNumber('substitution')->name('purchase-substitutions.reject');
        Route::patch('/purchase-orders/{purchaseOrder}/lines/{line}/price', [PurchaseOrderController::class, 'updateLinePrice'])->whereNumber(['purchaseOrder', 'line'])->name('purchase-orders.lines.price');
        Route::post('/purchase-orders/{purchaseOrder}/lines/{line}/close', [PurchaseOrderController::class, 'closeLineRemainder'])->whereNumber(['purchaseOrder', 'line'])->name('purchase-orders.lines.close');
        // PUR-04 T04: purchase-order documents, issued revisions and the request for quotation (live-only).
        Route::get('/purchase-orders/{purchaseOrder}/pdf', [PurchaseOrderDocumentController::class, 'pdf'])->whereNumber('purchaseOrder')->middleware('throttle:30,1')->name('purchase-orders.pdf');
        Route::get('/purchase-orders/{purchaseOrder}/revisions/{revision}/pdf', [PurchaseOrderDocumentController::class, 'revisionPdf'])->whereNumber(['purchaseOrder', 'revision'])->middleware('throttle:30,1')->name('purchase-orders.revisions.pdf');
        Route::post('/purchase-orders/{purchaseOrder}/revisions', [PurchaseOrderDocumentController::class, 'issueRevision'])->whereNumber('purchaseOrder')->middleware('throttle:30,1')->name('purchase-orders.revisions.store');
        Route::get('/consultations/{consultation}/pdf', [PurchaseOrderDocumentController::class, 'consultationPdf'])->whereNumber('consultation')->middleware('throttle:30,1')->name('consultations.pdf');
        // PUR-04 T05: sending purchasing documents, and the archive of issued revisions and sendings (live-only).
        Route::post('/purchase-orders/{purchaseOrder}/email', [PurchaseOrderDocumentController::class, 'email'])->whereNumber('purchaseOrder')->middleware('throttle:20,1')->name('purchase-orders.email');
        Route::post('/purchase-orders/{purchaseOrder}/whatsapp-link', [PurchaseOrderDocumentController::class, 'whatsapp'])->whereNumber('purchaseOrder')->middleware('throttle:20,1')->name('purchase-orders.whatsapp');
        Route::post('/consultations/{consultation}/email', [PurchaseOrderDocumentController::class, 'consultationEmail'])->whereNumber('consultation')->middleware('throttle:20,1')->name('consultations.email');
        Route::post('/consultations/{consultation}/whatsapp-link', [PurchaseOrderDocumentController::class, 'consultationWhatsapp'])->whereNumber('consultation')->middleware('throttle:20,1')->name('consultations.whatsapp');
        Route::get('/archive', [PurchasingArchiveController::class, 'index'])->name('archive.index');
        // PUR-04 T02/T03: supplier consultations (RFQ), answers, award and conversion (live-only).
        Route::get('/consultations', [SupplierConsultationController::class, 'index'])->name('consultations.index');
        Route::get('/consultations/create', [SupplierConsultationController::class, 'create'])->name('consultations.create');
        Route::post('/consultations', [SupplierConsultationController::class, 'store'])->middleware('throttle:30,1')->name('consultations.store');
        Route::get('/consultations/{consultation}', [SupplierConsultationController::class, 'show'])->whereNumber('consultation')->name('consultations.show');
        Route::get('/consultations/{consultation}/edit', [SupplierConsultationController::class, 'edit'])->whereNumber('consultation')->name('consultations.edit');
        Route::put('/consultations/{consultation}', [SupplierConsultationController::class, 'update'])->whereNumber('consultation')->middleware('throttle:30,1')->name('consultations.update');
        Route::post('/consultations/{consultation}/send', [SupplierConsultationController::class, 'send'])->whereNumber('consultation')->middleware('throttle:30,1')->name('consultations.send');
        Route::post('/consultations/{consultation}/close', [SupplierConsultationController::class, 'close'])->whereNumber('consultation')->middleware('throttle:30,1')->name('consultations.close');
        Route::post('/consultations/{consultation}/cancel', [SupplierConsultationController::class, 'cancel'])->whereNumber('consultation')->middleware('throttle:30,1')->name('consultations.cancel');
        Route::post('/consultations/{consultation}/quotations', [SupplierConsultationController::class, 'recordQuotation'])->whereNumber('consultation')->middleware('throttle:30,1')->name('consultations.quotations.store');
        Route::post('/supplier-quotations/{quotation}/reject', [SupplierConsultationController::class, 'rejectQuotation'])->whereNumber('quotation')->middleware('throttle:30,1')->name('supplier-quotations.reject');
        Route::post('/consultations/{consultation}/award', [SupplierConsultationController::class, 'award'])->whereNumber('consultation')->middleware('throttle:30,1')->name('consultations.award');
        Route::post('/consultations/{consultation}/convert', [SupplierConsultationController::class, 'convert'])->whereNumber('consultation')->middleware('throttle:30,1')->name('consultations.convert');
        // PUR-04 T06: purchasing attachments (purchase_order | supplier_consultation | supplier_quotation | purchase_request).
        Route::post('/attachments/{type}/{id}', [ProcurementAttachmentController::class, 'store'])->whereIn('type', ['purchase_order', 'supplier_consultation', 'supplier_quotation', 'purchase_request'])->whereNumber('id')->middleware('throttle:20,1')->name('attachments.store');
        Route::get('/attachments/{attachment}', [ProcurementAttachmentController::class, 'show'])->whereNumber('attachment')->name('attachments.show');
        Route::delete('/attachments/{attachment}', [ProcurementAttachmentController::class, 'destroy'])->whereNumber('attachment')->middleware('throttle:20,1')->name('attachments.destroy');
        Route::get('/suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
        Route::post('/suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
        Route::patch('/suppliers/{supplier}', [SupplierController::class, 'update'])->name('suppliers.update');
        Route::get('/suppliers/{supplier}', [SupplierController::class, 'show'])->whereNumber('supplier')->name('suppliers.show');
        // Supplier catalog (B1): which suppliers supply which variant, on which terms.
        Route::get('/supplier-catalog/supplier-options', [SupplierCatalogController::class, 'supplierOptions'])->name('supplier-catalog.supplier-options');
        Route::get('/supplier-catalog/variant-options', [SupplierCatalogController::class, 'variantOptions'])->name('supplier-catalog.variant-options');
        Route::post('/supplier-catalog', [SupplierCatalogController::class, 'store'])->name('supplier-catalog.store');
        Route::patch('/supplier-catalog/{productVariantSupplier}', [SupplierCatalogController::class, 'update'])->whereNumber('productVariantSupplier')->name('supplier-catalog.update');
        Route::patch('/{procurement}/supplier', [ProcurementController::class, 'changeSupplier'])->name('supplier');
        Route::post('/{procurement}/cancel', [ProcurementController::class, 'cancel'])->name('cancel');
    });

    // Articles hors stock (Part B): unresolved requests for an article that is
    // not yet a catalogue Product/ProductVariant. Distinct queue from the
    // supplier procurement list above — see OutOfStockArticleController.
    Route::prefix('procurement/out-of-stock-articles')->name('procurement.out-of-stock-articles.')->group(function () {
        Route::get('/', [OutOfStockArticleController::class, 'index'])->name('index');
        Route::get('/{article}/variant-search', [OutOfStockArticleController::class, 'variantSearch'])->name('variant-search');
        Route::post('/{article}/resolve', [OutOfStockArticleController::class, 'resolve'])->name('resolve');
    });

    // Salesperson self-service commission view — always scoped to the
    // authenticated user (commissions.own.view), never to a request parameter.
    Route::get('/my-commissions', [MyCommissionController::class, 'index'])->name('commissions.own');

    // Export Studio: one preview/download pipeline for the report exports. Each report definition authorizes itself.
    Route::prefix('exports')->name('exports.')->group(function () {
        Route::middleware('throttle:60,1,export-preview')->group(function () {
            Route::get('/{report}/options', [ExportStudioController::class, 'options'])->name('options');
            Route::post('/{report}/preview', [ExportStudioController::class, 'preview'])->name('preview');
            Route::post('/{report}/templates', [ExportStudioController::class, 'storeTemplate'])->name('templates.store');
            Route::put('/{report}/templates/{template}', [ExportStudioController::class, 'updateTemplate'])->whereNumber('template')->name('templates.update');
            Route::delete('/{report}/templates/{template}', [ExportStudioController::class, 'destroyTemplate'])->whereNumber('template')->name('templates.destroy');
        });
        Route::post('/{report}/download', [ExportStudioController::class, 'download'])->middleware('throttle:10,1,export-download')->name('download');
    });

    // Finance V1 — read-only reporting over existing Sales/Invoice/Payment data.
    // Authorization is Finance's own path (finance.view / finance.export /
    // finance.receivables.view via FinanceAccessGuard), never
    // InvoicePolicy/PaymentPolicy — see FinanceAccessGuard for why. The store
    // filter here is independent of the user's active-store switcher.
    Route::prefix('finance')->name('finance.')->middleware(PersistFinanceContext::class)->group(function () {
        Route::get('/', [FinanceDashboardController::class, 'index'])->name('index');
        Route::get('/ventes', [FinanceDashboardController::class, 'ventes'])->name('ventes');
        Route::get('/facturation', [FinanceDashboardController::class, 'facturation'])->name('facturation');
        Route::get('/encaissements', [FinanceDashboardController::class, 'encaissements'])->name('encaissements');
        Route::get('/creances', [FinanceDashboardController::class, 'creances'])->name('creances');
        Route::get('/journal', [FinanceJournalController::class, 'index'])->name('journal');

        // Finance clients (Phase 1 UI/UX): entry routes. The four aliases below run the EXISTING controllers
        // unchanged (same authorization, scopes, data); legacy URLs keep working. The others are read-only
        // composition / placeholder pages, server-authorized by FinanceAccessGuard.
        Route::prefix('clients')->name('clients.')->group(function () {
            Route::get('/', [FinanceClientsController::class, 'overview'])->name('overview');
            Route::get('/comptes', [CustomerAccountsController::class, 'index'])->name('accounts');
            Route::get('/comptes/export/{format}', [CustomerAccountsController::class, 'export'])->whereIn('format', ['csv', 'xlsx'])->middleware('throttle:10,1')->name('accounts.export');
            Route::get('/comptes/{customer}', [CustomerAccountsController::class, 'show'])->whereNumber('customer')->name('accounts.show');
            Route::get('/comptes/{customer}/releve/{format}', [CustomerAccountsController::class, 'statementExport'])->whereNumber('customer')->whereIn('format', ['pdf', 'xlsx'])->middleware('throttle:10,1')->name('accounts.statement');
            Route::post('/comptes/{customer}/solde-ouverture', [CustomerAccountsController::class, 'recordOpeningBalance'])->whereNumber('customer')->middleware('throttle:20,1')->name('accounts.opening.store');
            Route::post('/comptes/{customer}/solde-ouverture/{openingBalance}/inverser', [CustomerAccountsController::class, 'reverseOpeningBalance'])->whereNumber(['customer', 'openingBalance'])->middleware('throttle:20,1')->name('accounts.opening.reverse');
            Route::post('/comptes/{customer}/conditions', [CustomerAccountsController::class, 'saveTerms'])->whereNumber('customer')->middleware('throttle:20,1')->name('accounts.terms');
            Route::post('/comptes/{customer}/reglement/apercu', [CustomerAccountsController::class, 'previewSettlement'])->whereNumber('customer')->name('accounts.settlement.preview');
            Route::post('/comptes/{customer}/reglement', [CustomerAccountsController::class, 'settle'])->whereNumber('customer')->middleware('throttle:20,1')->name('accounts.settlement.store');
            Route::post('/comptes/{customer}/echeancier/{order}', [CustomerAccountsController::class, 'saveSchedule'])->whereNumber(['customer', 'order'])->middleware('throttle:20,1')->name('accounts.schedule.save');
            Route::post('/comptes/{customer}/promesses', [CustomerAccountsController::class, 'createPromise'])->whereNumber('customer')->middleware('throttle:20,1')->name('accounts.promise.store');
            Route::post('/comptes/{customer}/promesses/{promise}', [CustomerAccountsController::class, 'promiseStatus'])->whereNumber(['customer', 'promise'])->middleware('throttle:20,1')->name('accounts.promise.status');
            Route::get('/credit', [CustomerCreditController::class, 'index'])->name('credit');
            Route::post('/credit/politique', [CustomerCreditController::class, 'savePolicy'])->middleware('throttle:20,1')->name('credit.policy');
            Route::post('/credit/exceptions', [CustomerCreditController::class, 'grantException'])->middleware('throttle:20,1')->name('credit.exception');
            Route::get('/avances', [CustomerAdvancesController::class, 'index'])->name('advances');
            Route::get('/avances/export/{format}', [CustomerAdvancesController::class, 'export'])->whereIn('format', ['csv', 'xlsx'])->middleware('throttle:10,1')->name('advances.export');
            Route::get('/instruments', [CustomerInstrumentsController::class, 'index'])->name('instruments');
            Route::get('/instruments/export/{format}', [CustomerInstrumentsController::class, 'export'])->whereIn('format', ['csv', 'xlsx'])->middleware('throttle:10,1')->name('instruments.export');
            Route::post('/instruments', [CustomerInstrumentsController::class, 'store'])->middleware('throttle:30,1')->name('instruments.store');
            Route::post('/instruments/{instrument}/etat', [CustomerInstrumentsController::class, 'transition'])->whereNumber('instrument')->middleware('throttle:30,1')->name('instruments.transition');
            Route::get('/creances/relances/apercu', [CustomerRemindersController::class, 'preview'])->middleware('throttle:60,1')->name('reminders.preview');
            Route::post('/creances/relances/suivi', [CustomerRemindersController::class, 'followUp'])->middleware('throttle:30,1')->name('reminders.follow_up');
            Route::post('/creances/relances/modele', [CustomerRemindersController::class, 'saveTemplate'])->middleware('throttle:20,1')->name('reminders.template');
            Route::get('/creances/balance-agee/export/{format}', [FinanceClientsController::class, 'agingExport'])->whereIn('format', ['csv', 'xlsx'])->middleware('throttle:10,1')->name('aging.export');
            Route::post('/comptes/{customer}/avances/{payment}/affecter', [CustomerAccountsController::class, 'allocateAdvance'])->whereNumber(['customer', 'payment'])->middleware('throttle:20,1')->name('accounts.advance.allocate');
            Route::post('/comptes/{customer}/avances/{payment}/solde-ouverture/{openingBalance}', [CustomerAccountsController::class, 'settleOpeningBalance'])->whereNumber(['customer', 'payment', 'openingBalance'])->middleware('throttle:20,1')->name('accounts.advance.opening');
            Route::post('/comptes/{customer}/avances/{payment}/solde-ouverture/{settlement}/retirer', [CustomerAccountsController::class, 'releaseOpeningSettlement'])->whereNumber(['customer', 'payment', 'settlement'])->middleware('throttle:20,1')->name('accounts.advance.opening.release');
            Route::post('/comptes/{customer}/avances/{payment}/desaffecter/{order}', [CustomerAccountsController::class, 'deallocateAdvance'])->whereNumber(['customer', 'payment', 'order'])->middleware('throttle:20,1')->name('accounts.advance.deallocate');
            Route::get('/facturation', [FinanceDashboardController::class, 'facturation'])->name('invoicing');
            Route::get('/encaissements', [FinanceDashboardController::class, 'encaissements'])->name('collections');
            Route::get('/creances', [FinanceDashboardController::class, 'creances'])->name('receivables');
            Route::get('/journal/export/{format}', [FinanceJournalController::class, 'export'])->whereIn('format', ['csv', 'xlsx'])->middleware('throttle:10,1')->name('journal.export');
            Route::get('/journal', [FinanceJournalController::class, 'index'])->name('journal');
            Route::get('/rapports', [FinanceClientsController::class, 'reports'])->name('reports');
            Route::get('/rapports/rentabilite/export/{format}', [FinanceClientsController::class, 'profitabilityExport'])->whereIn('format', ['csv', 'xlsx'])->middleware('throttle:10,1')->name('profitability.export');
        });
        Route::get('/personnel', [FinanceClientsController::class, 'planned'])->defaults('page', 'personnel')->name('personnel');
        Route::get('/ca-encaisse', [FinanceDashboardController::class, 'caEncaisse'])->name('ca-encaisse');
        Route::get('/dossier-comptable', [FinanceAccountingPackageController::class, 'index'])->name('accounting-package');
        // UX-R13: simplified entry points over the existing finance services.
        Route::get('/espaces/activite', [FinanceWorkspaceController::class, 'activity'])->name('workspaces.activity');
        Route::get('/espaces/tresorerie', [FinanceWorkspaceController::class, 'treasury'])->name('workspaces.treasury');
        Route::get('/dossier-comptable/export', [FinanceAccountingPackageController::class, 'export'])->middleware('throttle:10,1')->name('accounting-package.export');
        Route::get('/situation-fin-de-mois', [FinanceMonthlySituationController::class, 'index'])->name('monthly-situation.index');
        // GF-04/05: the same obligation register and actions without the month-end closing panels.
        Route::get('/depenses', [FinanceMonthlySituationController::class, 'index'])->name('expenses');
        Route::get('/situation-fin-de-mois/export/xlsx', [FinanceMonthReviewController::class, 'export'])
            ->middleware('throttle:10,1')->name('monthly-situation.export.xlsx');
        Route::post('/situation-fin-de-mois/review', [FinanceMonthReviewController::class, 'review'])->name('monthly-situation.review');
        Route::post('/situation-fin-de-mois/close', [FinanceMonthReviewController::class, 'close'])
            ->middleware('throttle:10,1')->name('monthly-situation.close');
        Route::post('/situation-fin-de-mois/reopen', [FinanceMonthReviewController::class, 'reopen'])
            ->middleware('throttle:10,1')->name('monthly-situation.reopen');
        Route::get('/situation-fin-de-mois/charges-recurrentes', [FinanceRecurringObligationController::class, 'index'])->name('monthly-situation.recurring.index');
        Route::post('/situation-fin-de-mois/charges-recurrentes', [FinanceRecurringObligationController::class, 'store'])->name('monthly-situation.recurring.store');
        Route::patch('/situation-fin-de-mois/charges-recurrentes/{recurringTemplate}', [FinanceRecurringObligationController::class, 'update'])->name('monthly-situation.recurring.update');
        Route::post('/situation-fin-de-mois/charges-recurrentes/{recurringTemplate}/deactivate', [FinanceRecurringObligationController::class, 'deactivate'])->name('monthly-situation.recurring.deactivate');
        Route::post('/situation-fin-de-mois/charges-recurrentes/{recurringTemplate}/reactivate', [FinanceRecurringObligationController::class, 'reactivate'])->name('monthly-situation.recurring.reactivate');
        Route::post('/situation-fin-de-mois/charges-recurrentes/generate', [FinanceRecurringObligationController::class, 'generate'])->name('monthly-situation.recurring.generate');
        Route::get('/situation-fin-de-mois/echeanciers-fournisseurs', [FinanceSupplierInstallmentController::class, 'index'])->name('monthly-situation.installments.index');
        Route::post('/situation-fin-de-mois/echeanciers-fournisseurs', [FinanceSupplierInstallmentController::class, 'store'])->name('monthly-situation.installments.store');
        Route::get('/situation-fin-de-mois/echeanciers-fournisseurs/{installmentPlan}', [FinanceSupplierInstallmentController::class, 'show'])->name('monthly-situation.installments.show');
        Route::patch('/situation-fin-de-mois/echeanciers-fournisseurs/{installmentPlan}', [FinanceSupplierInstallmentController::class, 'update'])->name('monthly-situation.installments.update');
        Route::post('/situation-fin-de-mois/obligations/{obligation}/instruments', [FinancePaymentInstrumentController::class, 'store'])->name('monthly-situation.instruments.store');
        Route::post('/situation-fin-de-mois/instruments/{instrument}/present', [FinancePaymentInstrumentController::class, 'present'])->name('monthly-situation.instruments.present');
        Route::post('/situation-fin-de-mois/instruments/{instrument}/cancel', [FinancePaymentInstrumentController::class, 'cancel'])->name('monthly-situation.instruments.cancel');
        Route::post('/situation-fin-de-mois/instruments/{instrument}/clear', [FinancePaymentInstrumentController::class, 'clear'])->name('monthly-situation.instruments.clear');
        Route::post('/situation-fin-de-mois/expected-collections', [FinanceExpectedCollectionController::class, 'store'])->name('monthly-situation.expected-collections.store');
        Route::patch('/situation-fin-de-mois/expected-collections/{expectedCollection}', [FinanceExpectedCollectionController::class, 'update'])->name('monthly-situation.expected-collections.update');
        Route::post('/situation-fin-de-mois/expected-collections/{expectedCollection}/cancel', [FinanceExpectedCollectionController::class, 'cancel'])->name('monthly-situation.expected-collections.cancel');
        Route::post('/situation-fin-de-mois/expected-collections/{expectedCollection}/match', [FinanceExpectedCollectionController::class, 'match'])->name('monthly-situation.expected-collections.match');
        Route::post('/situation-fin-de-mois/obligations', [FinanceMonthlySituationController::class, 'store'])->name('monthly-situation.obligations.store');
        Route::patch('/situation-fin-de-mois/obligations/{obligation}', [FinanceMonthlySituationController::class, 'update'])->name('monthly-situation.obligations.update');
        Route::post('/situation-fin-de-mois/obligations/{obligation}/cancel', [FinanceMonthlySituationController::class, 'cancel'])->name('monthly-situation.obligations.cancel');
        Route::post('/situation-fin-de-mois/outgoing-payments', [FinanceMonthlySituationController::class, 'payment'])
            ->middleware('throttle:20,1')->name('monthly-situation.payments.store');
        Route::post('/situation-fin-de-mois/outgoing-payments/{outgoingPayment}/reverse', [FinanceMonthlySituationController::class, 'reverse'])
            ->middleware('throttle:10,1')->name('monthly-situation.payments.reverse');
        // PUR-08: supplier advances (live only, same permission as the outgoing payments above).
        Route::post('/supplier-advances', [\App\Http\Controllers\Finance\SupplierAdvanceController::class, 'store'])->middleware('throttle:20,1')->name('supplier-advances.store');
        Route::post('/supplier-advances/{payment}/allocations', [\App\Http\Controllers\Finance\SupplierAdvanceController::class, 'allocate'])->whereNumber('payment')->middleware('throttle:20,1')->name('supplier-advances.allocate');
        Route::post('/supplier-advances/{payment}/allocations/{allocation}/deallocate', [\App\Http\Controllers\Finance\SupplierAdvanceController::class, 'deallocate'])->whereNumber(['payment', 'allocation'])->middleware('throttle:10,1')->name('supplier-advances.deallocate');
        // Supplier invoices (Phase 2 Sprint 1). Kill switch + Test Mode answer 404 in the controller middleware; Test Mode
        // also denies these routes through the sandbox route allowlist (not listed there).
        Route::get('/factures-fournisseurs', [SupplierInvoiceController::class, 'index'])->name('supplier-invoices.index');
        Route::get('/factures-fournisseurs/nouvelle', [SupplierInvoiceController::class, 'create'])->name('supplier-invoices.create');
        Route::post('/factures-fournisseurs', [SupplierInvoiceController::class, 'store'])->middleware('throttle:30,1')->name('supplier-invoices.store');
        Route::get('/factures-fournisseurs/variant-search', SupplierInvoiceVariantSearchController::class)->middleware('throttle:60,1')->name('supplier-invoices.variant-search');
        Route::get('/factures-fournisseurs/{supplierInvoice}', [SupplierInvoiceController::class, 'show'])->whereNumber('supplierInvoice')->name('supplier-invoices.show');
        Route::get('/factures-fournisseurs/{supplierInvoice}/pdf', [SupplierInvoiceController::class, 'pdf'])->whereNumber('supplierInvoice')->middleware('throttle:30,1')->name('supplier-invoices.pdf');
        Route::post('/factures-fournisseurs/{supplierInvoice}/send', [SupplierInvoiceController::class, 'send'])->whereNumber('supplierInvoice')->middleware('throttle:10,1')->name('supplier-invoices.send');
        Route::get('/factures-fournisseurs/{supplierInvoice}/modifier', [SupplierInvoiceController::class, 'edit'])->whereNumber('supplierInvoice')->name('supplier-invoices.edit');
        Route::put('/factures-fournisseurs/{supplierInvoice}', [SupplierInvoiceController::class, 'update'])->whereNumber('supplierInvoice')->middleware('throttle:30,1')->name('supplier-invoices.update');
        Route::post('/factures-fournisseurs/{supplierInvoice}/attachments', [SupplierInvoiceAttachmentController::class, 'store'])->whereNumber('supplierInvoice')->middleware('throttle:20,1')->name('supplier-invoices.attachments.store');
        Route::get('/factures-fournisseurs/{supplierInvoice}/attachments/{attachment}', [SupplierInvoiceAttachmentController::class, 'show'])->whereNumber(['supplierInvoice', 'attachment'])->name('supplier-invoices.attachments.show');
        Route::delete('/factures-fournisseurs/{supplierInvoice}/attachments/{attachment}', [SupplierInvoiceAttachmentController::class, 'destroy'])->whereNumber(['supplierInvoice', 'attachment'])->name('supplier-invoices.attachments.destroy');
        Route::post('/factures-fournisseurs/{supplierInvoice}/approve', [SupplierInvoiceController::class, 'approve'])->whereNumber('supplierInvoice')->middleware('throttle:20,1')->name('supplier-invoices.approve');
        Route::post('/factures-fournisseurs/{supplierInvoice}/void', [SupplierInvoiceController::class, 'void'])->whereNumber('supplierInvoice')->middleware('throttle:10,1')->name('supplier-invoices.void');
        // PUR-07: supplier credit notes (AVF-) and their allocations to payables. Live only.
        Route::get('/supplier-credit-notes', [\App\Http\Controllers\Finance\SupplierCreditNoteController::class, 'index'])->name('supplier-credit-notes.index');
        Route::get('/supplier-credit-notes/create', [\App\Http\Controllers\Finance\SupplierCreditNoteController::class, 'create'])->name('supplier-credit-notes.create');
        Route::post('/supplier-credit-notes', [\App\Http\Controllers\Finance\SupplierCreditNoteController::class, 'store'])->middleware('throttle:30,1')->name('supplier-credit-notes.store');
        Route::get('/supplier-credit-notes/{supplierCreditNote}', [\App\Http\Controllers\Finance\SupplierCreditNoteController::class, 'show'])->whereNumber('supplierCreditNote')->name('supplier-credit-notes.show');
        Route::get('/supplier-credit-notes/{supplierCreditNote}/pdf', [\App\Http\Controllers\Finance\SupplierCreditNoteController::class, 'pdf'])->whereNumber('supplierCreditNote')->middleware('throttle:30,1')->name('supplier-credit-notes.pdf');
        Route::post('/supplier-credit-notes/{supplierCreditNote}/send', [\App\Http\Controllers\Finance\SupplierCreditNoteController::class, 'send'])->whereNumber('supplierCreditNote')->middleware('throttle:10,1')->name('supplier-credit-notes.send');
        Route::get('/supplier-credit-notes/{supplierCreditNote}/edit', [\App\Http\Controllers\Finance\SupplierCreditNoteController::class, 'edit'])->whereNumber('supplierCreditNote')->name('supplier-credit-notes.edit');
        Route::put('/supplier-credit-notes/{supplierCreditNote}', [\App\Http\Controllers\Finance\SupplierCreditNoteController::class, 'update'])->whereNumber('supplierCreditNote')->middleware('throttle:30,1')->name('supplier-credit-notes.update');
        Route::post('/supplier-credit-notes/{supplierCreditNote}/approve', [\App\Http\Controllers\Finance\SupplierCreditNoteController::class, 'approve'])->whereNumber('supplierCreditNote')->middleware('throttle:30,1')->name('supplier-credit-notes.approve');
        Route::post('/supplier-credit-notes/{supplierCreditNote}/void', [\App\Http\Controllers\Finance\SupplierCreditNoteController::class, 'void'])->whereNumber('supplierCreditNote')->middleware('throttle:30,1')->name('supplier-credit-notes.void');
        Route::post('/supplier-credit-notes/{supplierCreditNote}/allocations', [\App\Http\Controllers\Finance\SupplierCreditNoteController::class, 'allocate'])->whereNumber('supplierCreditNote')->middleware('throttle:30,1')->name('supplier-credit-notes.allocate');
        Route::post('/supplier-credit-notes/{supplierCreditNote}/allocations/{allocation}/reverse', [\App\Http\Controllers\Finance\SupplierCreditNoteController::class, 'reverseAllocation'])->whereNumber(['supplierCreditNote', 'allocation'])->middleware('throttle:30,1')->name('supplier-credit-notes.allocations.reverse');
        Route::get('/commissions', [CommissionDashboardController::class, 'index'])->name('commissions.dashboard');
        Route::get('/commissions/salespeople/{salesperson}', [CommissionDashboardController::class, 'salesperson'])
            ->where('salesperson', '[0-9]+|unattributed')->name('commissions.salesperson');
        Route::get('/commissions/rules', [CommissionRuleController::class, 'index'])->name('commissions.rules.index');
        Route::post('/commissions/rules', [CommissionRuleController::class, 'store'])->name('commissions.rules.store');
        Route::put('/commissions/rules/{commissionRule}', [CommissionRuleController::class, 'update'])->name('commissions.rules.update');
        Route::post('/commissions/rules/{commissionRule}/duplicate', [CommissionRuleController::class, 'duplicate'])->name('commissions.rules.duplicate');
        Route::post('/commissions/rules/{commissionRule}/activate', [CommissionRuleController::class, 'activate'])->name('commissions.rules.activate');
        Route::post('/commissions/rules/{commissionRule}/archive', [CommissionRuleController::class, 'archive'])->name('commissions.rules.archive');
        Route::post('/commissions/rules/{commissionRule}/simulate', [CommissionRuleController::class, 'simulate'])->name('commissions.rules.simulate');
        Route::get('/commissions/ledger', [CommissionLedgerController::class, 'index'])->name('commissions.ledger.index');
        Route::get('/commissions/ledger/{commissionEntry}', [CommissionLedgerController::class, 'show'])->name('commissions.ledger.show');
        Route::post('/commissions/ledger/approve', [CommissionLedgerController::class, 'approve'])->name('commissions.ledger.approve');
        Route::post('/commissions/ledger/mark-paid', [CommissionLedgerController::class, 'markPaid'])->name('commissions.ledger.mark-paid');
        Route::post('/commissions/ledger/reconcile', [CommissionLedgerController::class, 'reconcile'])->name('commissions.ledger.reconcile');
        Route::middleware('throttle:10,1')->group(function () {
            Route::get('/export/xlsx', [FinanceExportController::class, 'xlsx'])->name('export.xlsx');
            Route::get('/export/pdf', [FinanceExportController::class, 'pdf'])->name('export.pdf');
            Route::get('/export/invoices', [FinanceExportController::class, 'invoicesPdf'])->name('export.invoices');
            Route::get('/facturation/export/xlsx', [FinanceExportController::class, 'invoiceRegisterXlsx'])->name('invoices.export.xlsx');
            Route::get('/facturation/export/pdf', [FinanceExportController::class, 'invoiceRegisterPdf'])->name('invoices.export.pdf');
            Route::get('/facturation/export/invoices-zip', [FinanceExportController::class, 'invoiceRegisterZip'])->name('invoices.export.zip');
            Route::get('/facturation/export/unbilled-xlsx', [FinanceExportController::class, 'unbilledOrdersXlsx'])->name('invoices.unbilled.export.xlsx');
            Route::get('/facturation/export/unbilled-pdf', [FinanceExportController::class, 'unbilledOrdersPdf'])->name('invoices.unbilled.export.pdf');
            Route::get('/ca-encaisse/export/xlsx', [FinanceExportController::class, 'caEncaisseXlsx'])->name('ca-encaisse.export.xlsx');
            Route::get('/ca-encaisse/export/dossier', [FinanceExportController::class, 'caEncaisseDossier'])->name('ca-encaisse.export.dossier');
            Route::get('/ca-encaisse/export/pdf', [FinanceExportController::class, 'caEncaissePdf'])->name('ca-encaisse.export.pdf');
            Route::get('/ca-encaisse/export/invoices-zip', [FinanceExportController::class, 'caEncaisseInvoicesZip'])->name('ca-encaisse.export.invoices-zip');
            Route::get('/ca-encaisse/export/full-package', [FinanceExportController::class, 'caEncaisseFullPackage'])->name('ca-encaisse.export.full-package');
            Route::get('/commissions/export/xlsx', [CommissionDashboardController::class, 'exportXlsx'])->name('commissions.export.xlsx');
            Route::get('/commissions/export/pdf', [CommissionDashboardController::class, 'exportPdf'])->name('commissions.export.pdf');
        });
    });
});

// Public, signature-gated read of one issued Invoice PDF (used for WhatsApp/email
// sharing). Not behind `auth`: the temporary signature is the authorisation and
// binds the URL to a single invoice id + expiry.
Route::get('/invoices/{invoice}/shared-pdf', [DocumentRenderingController::class, 'sharedInvoicePdf'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('invoices.shared-pdf');

// MCP-8: short-lived signed PDF link for MCP clients (connection-bound; the
// connection, scope and permission are re-checked by the controller). The
// signature ignores client-added tracking parameters (see the middleware).
Route::get('/mcp/documents/quotations/{quotation}', McpQuotationDocumentController::class)
    ->whereNumber('quotation')
    ->middleware([ValidateMcpDocumentSignature::class, 'throttle:30,1'])
    ->name('mcp.documents.quotation');
Route::get('/mcp/documents/invoices/{invoice}', McpInvoiceDocumentController::class)
    ->whereNumber('invoice')
    ->middleware([ValidateMcpDocumentSignature::class, 'throttle:30,1'])
    ->name('mcp.documents.invoice');

// Public, signature-gated download of one shipment proof shared with the
// customer ("Partager au client" over WhatsApp). The temporary signature binds
// the URL to one attachment id + expiry; the controller re-checks the shipment.
Route::get('/shared/fulfillment-proofs/{attachment}', [FulfillmentController::class, 'sharedProof'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('fulfillments.shared-proof');

// Public, signature-gated read of one issued Devis PDF (WhatsApp / email sharing).
Route::get('/quotations/{quotation}/shared-pdf', [QuotationRenderingController::class, 'shared'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('quotations.shared-pdf');

// Public, signature-gated read of one issued purchase-order revision, or one request for quotation addressed to an
// invited supplier (WhatsApp sharing, PUR-04).
Route::get('/shared/purchase-orders/{purchaseOrder}/revisions/{revision}', [SharedPurchasingDocumentController::class, 'purchaseOrder'])
    ->whereNumber(['purchaseOrder', 'revision'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('procurement.purchase-orders.shared-pdf');
Route::get('/shared/consultations/{consultation}/suppliers/{supplier}', [SharedPurchasingDocumentController::class, 'consultation'])
    ->whereNumber(['consultation', 'supplier'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('procurement.consultations.shared-pdf');
