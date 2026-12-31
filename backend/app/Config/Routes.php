<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */

// ---------------------------------------------------------------------------
// Fase 1 - Fondasi. REST API di /api/v1 (PRD Bab 9).
//
// Filter urutan penting:
//   auth -> role (bila perlu) -> mustchangepassword (bila perlu) -> csrfapi
// mustchangepassword sengaja tidak dipasang di /me, /auth/change-password,
// /auth/logout dan /privacy-notice (FR-AUTH-03).
// ---------------------------------------------------------------------------

$routes->group('api/v1', ['namespace' => 'App\Controllers\Api\V1'], static function (RouteCollection $routes): void {
    // --- Publik (tanpa token) ------------------------------------------------
    $routes->get('meta/version', 'MetaController::version');
    $routes->get('privacy-notice', 'MetaController::privacyNotice');
    $routes->get('auth/csrf', 'AuthController::csrf');
    $routes->post('auth/login', 'AuthController::login', ['filter' => 'csrfapi']);

    // --- Publik: jadwal sholat, kalender, Al-Qur'an, dzikir (Fase 4) ---------
    $routes->get('cities', 'PrayerController::cities');
    $routes->get('prayer-schedules', 'PrayerController::schedules');
    $routes->get('calendar/hijri', 'CalendarController::hijri');
    $routes->get('calendar/fasting', 'CalendarController::fasting');
    $routes->get('quran/surahs', 'QuranController::surahs');
    $routes->get('quran/surahs/(:segment)', 'QuranController::surah/$1');
    $routes->get('quran/juz/(:segment)', 'QuranController::juz/$1');
    $routes->get('content/dhikr', 'ContentController::dhikr');

    // --- Wajib login, boleh diakses saat must_change_password = 1 ------------
    $routes->group('', ['filter' => 'auth'], static function (RouteCollection $routes): void {
        $routes->get('me', 'MeController::show');
        $routes->post('me/consents', 'MeController::grantConsent', ['filter' => 'csrfapi']);
        $routes->delete('me/consents/(:segment)', 'MeController::revokeConsent/$1', ['filter' => 'csrfapi']);

        $routes->post('auth/change-password', 'AuthController::changePassword', ['filter' => 'csrfapi']);
        $routes->post('auth/logout', 'AuthController::logout', ['filter' => 'csrfapi']);
    });

    // --- Wajib login dan sudah ganti password --------------------------------
    $routes->group('', ['filter' => ['auth', 'mustchangepassword', 'privacyconsent', 'csrfapi']], static function (RouteCollection $routes): void {
        // FR-PRY-02: preferensi kota jadwal sholat milik pengguna login.
        $routes->put('me/prayer-preference', 'MeController::prayerPreference');

        // FR-QRN-06: bookmark dan terakhir dibaca privat.
        $routes->get('bookmarks', 'BookmarkController::index');
        $routes->post('bookmarks', 'BookmarkController::store');
        $routes->put('bookmarks/last-read', 'BookmarkController::lastRead');
        $routes->delete('bookmarks/(:num)', 'BookmarkController::destroy/$1');
    });

    $routes->group('', ['filter' => ['auth', 'mustchangepassword']], static function (RouteCollection $routes): void {
        $routes->get('admin/my-groups', 'Admin\GroupsController::myGroups');

        // RPT-01 / YMY-01: siklus kelompok dalam cakupan aktor (semua peran).
        $routes->get('cycles', 'CyclesController::index');
    });

    // --- Peserta (Fase 2): scan QR dan izin/sakit ----------------------------
    // GET sessions/{id} sengaja tidak didaftarkan di sini: rute yang sama sudah
    // dipakai pembina di grup bawah. Pendaftaran ganda membuat CI4 memilih yang
    // pertama, dan pembina akan tertangkap pemeriksaan keanggotaan peserta lalu
    // dibalas 404. Peserta sendiri membaca sesinya lewat endpoint di bawah.
    $routes->group('mentoring', ['filter' => ['auth', 'mustchangepassword', 'privacyconsent', 'csrfapi']], static function (RouteCollection $routes): void {
        $routes->post('scan', 'MentoringParticipantController::scan');
        $routes->get('my-sessions', 'MentoringParticipantController::mySessions');
        $routes->get('my-sessions/(:num)', 'MentoringParticipantController::mySession/$1');
        $routes->post('sessions/(:num)/excuse', 'MentoringParticipantController::excuse/$1');
        $routes->get('attendance/history', 'MentoringParticipantController::history');
    });

    // --- Peserta: yaumiyah (Fase 3) -----------------------------------------
    // Semua data milik peserta sendiri; role:user menolak pembina (403) dan
    // layanan tetap memeriksa pemilik serta gender untuk halangan.
    $routes->group('yaumiyah', ['filter' => ['auth', 'mustchangepassword', 'role:user', 'privacyconsent', 'csrfapi']], static function (RouteCollection $routes): void {
        $routes->get('targets', 'YaumiyahController::targets');
        $routes->put('targets', 'YaumiyahController::updateTargets');

        $routes->get('logs', 'YaumiyahController::logs');
        $routes->patch('logs/(:segment)', 'YaumiyahController::patchLog/$1');

        $routes->post('tilawah', 'YaumiyahController::addTilawah');
        $routes->delete('tilawah/(:num)', 'YaumiyahController::deleteTilawah/$1');

        $routes->get('halangan', 'YaumiyahController::halanganIndex');
        $routes->post('halangan', 'YaumiyahController::halanganCreate');
        $routes->patch('halangan/(:num)', 'YaumiyahController::halanganUpdate/$1');
        $routes->delete('halangan/(:num)', 'YaumiyahController::halanganDelete/$1');

        $routes->get('summary', 'YaumiyahController::summary');
        $routes->get('stats', 'YaumiyahController::stats');
    });

    // --- Pembina / super admin: mentoring (Fase 2) ---------------------------
    $routes->group('mentoring', ['filter' => ['auth', 'mustchangepassword', 'role:admin', 'csrfapi']], static function (RouteCollection $routes): void {
        $routes->get('sessions', 'Admin\MentoringSessionsController::index');
        $routes->post('sessions', 'Admin\MentoringSessionsController::create');
        $routes->get('sessions/(:num)', 'Admin\MentoringSessionsController::show/$1');
        $routes->patch('sessions/(:num)', 'Admin\MentoringSessionsController::update/$1');
        $routes->post('sessions/(:num)/cancel', 'Admin\MentoringSessionsController::cancel/$1');
        $routes->post('sessions/(:num)/finalize', 'Admin\MentoringSessionsController::finalize/$1');
        $routes->get('sessions/(:num)/qr', 'Admin\MentoringSessionsController::qr/$1');
        $routes->get('sessions/(:num)/attendances', 'Admin\MentoringSessionsController::attendances/$1');
        $routes->post('sessions/(:num)/attendances/(:num)', 'Admin\MentoringSessionsController::setAttendance/$1/$2');
        $routes->put('sessions/(:num)/headcount', 'Admin\MentoringSessionsController::headcount/$1');

        $routes->get('attendance-logs/(:num)', 'Admin\MentoringSessionsController::attendanceLogs/$1');

        $routes->get('reports/attendance', 'Admin\MentoringSessionsController::report');
        $routes->get('reports/attendance/export', 'Admin\MentoringSessionsController::export');
        $routes->get('reports/needs-greeting', 'Admin\MentoringSessionsController::needsGreeting');

        // FR-RPT-01/02/03/06: laporan yaumiyah (hanya periode Final, BR-19).
        $routes->get('reports/yaumiyah', 'Admin\YaumiyahReportController::report');
    });

    // --- Admin / pembina -----------------------------------------------------
    $routes->group('admin', ['filter' => ['auth', 'mustchangepassword', 'role:admin', 'csrfapi']], static function (RouteCollection $routes): void {
        $routes->get('users', 'Admin\UsersController::index');
        $routes->post('users', 'Admin\UsersController::create');
        $routes->post('users/import', 'Admin\UsersController::import');
        $routes->get('users/(:num)', 'Admin\UsersController::show/$1');
        $routes->patch('users/(:num)', 'Admin\UsersController::update/$1');
        $routes->post('users/(:num)/reset-password', 'Admin\UsersController::resetPassword/$1');
        $routes->post('users/(:num)/deactivate', 'Admin\UsersController::deactivate/$1');
        $routes->post('users/(:num)/reactivate', 'Admin\UsersController::reactivate/$1');
        $routes->post('users/(:num)/memberships', 'Admin\UsersController::openMembership/$1');
        $routes->post('users/(:num)/memberships/close', 'Admin\UsersController::closeMembership/$1');

        $routes->get('groups', 'Admin\GroupsController::index');
        $routes->get('my-groups', 'Admin\GroupsController::myGroups');
    });

    // --- Super admin ---------------------------------------------------------
    $routes->group('admin', ['filter' => ['auth', 'mustchangepassword', 'role:super_admin', 'csrfapi']], static function (RouteCollection $routes): void {
        $routes->post('groups', 'Admin\GroupsController::create');
        $routes->patch('groups/(:num)', 'Admin\GroupsController::update/$1');
        $routes->put('groups/(:num)/mentors', 'Admin\GroupsController::setMentors/$1');

        $routes->put('users/(:num)/role', 'Admin\UsersController::changeRole/$1');
        $routes->post('privacy-notices', 'MetaController::publishPrivacyNotice');

        $routes->get('settings', 'Admin\SettingsController::index');
        $routes->put('settings', 'Admin\SettingsController::update');
    });
});
