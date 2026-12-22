<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Backup\Actions\CheckDatabaseBackups;
use App\Domain\Backup\Actions\DeleteOldBackups;
use App\Domain\Backup\BackupKey;
use App\Domain\Backup\BackupSettings;
use App\Domain\Backup\Enums\BackupStatus;
use App\Domain\Backup\Models\DatabaseBackup;
use App\Domain\Notification\Queries\RecentNotifications;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\Models\Setting;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Storage\Data\R2ConnectionTestResult;
use App\Domain\Storage\R2StorageSettings;
use App\Integrations\Storage\R2Manager;
use App\Models\User;
use App\Notifications\Backup\DatabaseBackupLate;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;

/*
 * The nightly copy of the database (D97). No test here reaches R2 or runs
 * pg_dump: a bucket held in memory and faked processes stand in, so what is
 * held is what Banij does around them.
 */

/** A bucket held in memory. */
class DatabaseBackupFakeR2 extends R2Manager
{
    /** @var array<string, string> */
    public array $files = [];

    public ?string $refuses = null;

    public bool $keepsEverything = false;

    public function sendFile(array $credentials, string $path, string $key): void
    {
        $this->files[$key] = (string) file_get_contents($path);
    }

    public function keysIn(array $credentials, string $folder): array
    {
        return array_values(array_filter(array_keys($this->files), fn (string $key) => str_starts_with($key, $folder)));
    }

    public function deleteKey(array $credentials, string $key): void
    {
        throw_if($this->keepsEverything, new RuntimeException('Access Denied'));

        unset($this->files[$key]);
    }

    public function testWriting(array $credentials): R2ConnectionTestResult
    {
        return $this->refuses === null ? R2ConnectionTestResult::success() : R2ConnectionTestResult::failure($this->refuses);
    }
}

function databaseBackupSettings(array $changes = []): void
{
    $settings = app(SettingsRepository::class);

    foreach ([
        BackupSettings::ENABLED => true,
        BackupSettings::ENDPOINT => 'https://backups.r2.cloudflarestorage.com',
        BackupSettings::BUCKET => 'banij-backups',
        BackupSettings::ACCESS_KEY_ID => 'backup-key',
        BackupSettings::SECRET_ACCESS_KEY => 'backup-secret',
        BackupSettings::PASSWORD => 'a long backup password',
        BackupSettings::KEEP_DAYS => 30,
        ...$changes,
    ] as $key => $value) {
        $settings->define($key, 'backup', match (true) {
            is_bool($value) => SettingType::Boolean,
            is_int($value) => SettingType::Integer,
            default => SettingType::String,
        });
        $settings->set($key, $value);
    }
}

/**
 * @return array<string, mixed>
 */
function databaseBackupForm(array $changes = []): array
{
    return [
        'endpoint' => 'https://backups.r2.cloudflarestorage.com', 'bucket' => 'banij-backups',
        'access_key_id' => 'backup-key', 'secret_access_key' => 'backup-secret',
        'password' => 'a long backup password', 'password_confirmation' => 'a long backup password',
        'keep_days' => 14, ...$changes,
    ];
}

function databaseBackupGood(CarbonImmutable $at): DatabaseBackup
{
    return DatabaseBackup::query()->create(['status' => BackupStatus::Done, 'object_key' => BackupKey::at($at), 'bytes' => 5, 'finished_at' => $at]);
}

/** Both processes work, unless one is said to fail. */
function databaseBackupProcesses(?string $failing = null): void
{
    Process::fake(function (PendingProcess $process) use ($failing) {
        $command = implode(' ', (array) $process->command);

        if ($failing !== null && str_contains($command, $failing)) {
            return Process::result(errorOutput: "{$failing}: it went wrong", exitCode: 1);
        }

        if (str_contains($command, 'pg_dump')) {
            file_put_contents($process->environment['BACKUP_FILE'], 'locked copy');
        }

        return Process::result();
    });
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->owner = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->owner->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();
    app()->instance(R2Manager::class, $this->r2 = new DatabaseBackupFakeR2);
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-22 03:00', 'Asia/Dhaka'));
});

describe('setting it up', function () {
    it('saves a bucket that was tried, locks away the secrets, and asks for the first copy', function () {
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('admin.backups.update'), databaseBackupForm())->assertSessionHasNoErrors();

        $settings = app(BackupSettings::class);

        expect($settings->isReady())->toBeTrue()
            ->and($settings->keepDays())->toBe(14)
            ->and($settings->password())->toBe('a long backup password')
            ->and(DatabaseBackup::query()->sole()->status)->toBe(BackupStatus::Waiting);

        foreach ([BackupSettings::ACCESS_KEY_ID => 'backup-key', BackupSettings::SECRET_ACCESS_KEY => 'backup-secret', BackupSettings::PASSWORD => 'a long backup password'] as $key => $secret) {
            expect(Setting::query()->where('key', $key)->value('value'))->not->toContain($secret);
        }

        $audit = json_encode(AuditLog::query()->where('action', 'backup.configured')->sole()->getAttributes());
        expect($audit)->toContain('banij-backups')->not->toContain('backup-secret')->not->toContain('a long backup password');

        $this->actingAs($this->owner)->get(route('admin.backups.index'))->assertOk()
            ->assertDontSee('backup-secret')->assertDontSee('backup-key')->assertDontSee('a long backup password')
            ->assertInertia(fn ($page) => $page->component('admin/backups/index')
                ->where('settings.has_keys', true)->where('settings.has_password', true)->where('settings.keep_days', 14)
                ->has('backups', 1));
    });

    it('refuses the bucket the uploaded files are in', function () {
        $settings = app(SettingsRepository::class);

        foreach ([R2StorageSettings::BUCKET => 'banij-backups', R2StorageSettings::ENDPOINT => 'https://backups.r2.cloudflarestorage.com/'] as $key => $value) {
            $settings->define($key, 'storage', SettingType::String);
            $settings->set($key, $value);
        }

        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('admin.backups.update'), databaseBackupForm())
            ->assertSessionHasErrors(['bucket' => __('backups.errors.same_bucket')]);

        expect(app(BackupSettings::class)->isConfigured())->toBeFalse();
    });

    it('saves nothing when a file cannot be put in the bucket and deleted again', function () {
        $this->r2->refuses = 'Access Denied';

        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('admin.backups.update'), databaseBackupForm())->assertSessionHasErrors('bucket');

        expect(app(BackupSettings::class)->isConfigured())->toBeFalse()
            ->and(DatabaseBackup::query()->count())->toBe(0);
    });

    it('keeps the saved keys and password when they are left blank', function () {
        databaseBackupSettings();

        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('admin.backups.update'), databaseBackupForm(['access_key_id' => '', 'secret_access_key' => '', 'password' => '', 'password_confirmation' => '', 'keep_days' => 60]))
            ->assertSessionHasNoErrors();

        expect(app(BackupSettings::class)->secretAccessKey())->toBe('backup-secret')
            ->and(app(BackupSettings::class)->password())->toBe('a long backup password')
            ->and(app(BackupSettings::class)->keepDays())->toBe(60);
    });

    it('asks for a confirmed password and two-step sign-in, and is closed to everyone else', function () {
        $this->actingAs($this->owner)->patch(route('admin.backups.update'), databaseBackupForm())->assertRedirect(route('password.confirm'));

        $this->owner->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
        $this->actingAs($this->owner->fresh())->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('admin.backups.update'), databaseBackupForm())->assertRedirect(route('security.edit'));
        expect(app(BackupSettings::class)->isConfigured())->toBeFalse();

        $other = testPlatformStaff(PlatformRole::OrderManager);
        $this->actingAs($other)->get(route('admin.backups.index'))->assertForbidden();
        $this->actingAs($other)->post(route('admin.backups.store'))->assertForbidden();
    });
});

describe('the nightly copy', function () {
    beforeEach(fn () => databaseBackupSettings());

    it('locks the database, reads the copy back, and sends it to the backup bucket', function () {
        databaseBackupProcesses();

        $this->artisan('backup:database')->assertSuccessful();

        $backup = DatabaseBackup::query()->sole();

        expect($backup->status)->toBe(BackupStatus::Done)
            ->and($backup->requested_by)->toBeNull()
            ->and($backup->object_key)->toBe('database/2026/12/banij-2026-12-21-210000Z.dump.enc')
            ->and($this->r2->files)->toBe([$backup->object_key => 'locked copy'])
            ->and($backup->bytes)->toBe(11)
            ->and($backup->sha256)->toBe(hash('sha256', 'locked copy'));

        Process::assertRan(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'openssl enc -d'));
        // Neither password where another user of the server could read it.
        Process::assertRan(fn (PendingProcess $process) => ! str_contains(implode(' ', (array) $process->command), 'a long backup password')
            && ! file_exists($process->environment['BACKUP_FILE']));
    });

    it('sends nothing that could not be dumped or read back, says why, and tries again an hour later', function (string $failing) {
        databaseBackupProcesses($failing);
        $this->artisan('backup:database')->assertSuccessful();

        expect($this->r2->files)->toBe([])
            ->and(DatabaseBackup::query()->sole()->status)->toBe(BackupStatus::Failed)
            ->and(DatabaseBackup::query()->sole()->error)->toContain('it went wrong');

        $this->travel(1)->hours();
        Process::swap(new Factory);
        databaseBackupProcesses();
        $this->artisan('backup:database')->assertSuccessful();

        expect($this->r2->files)->toHaveCount(1);
    })->with(['the dump' => 'pg_dump', 'reading it back' => 'pg_restore']);

    it('makes one good copy a night and none while backups are off', function () {
        databaseBackupProcesses();

        $this->artisan('backup:database');
        $this->travel(1)->hours();
        $this->artisan('backup:database');
        expect($this->r2->files)->toHaveCount(1);

        $this->travel(1)->days();
        $this->artisan('backup:database');
        expect($this->r2->files)->toHaveCount(2);

        databaseBackupSettings([BackupSettings::ENABLED => false]);
        $this->travel(1)->days();
        $this->artisan('backup:database');
        expect($this->r2->files)->toHaveCount(2);
    });

    it('takes the one asked for on the page, once', function () {
        databaseBackupProcesses();

        $this->actingAs($this->owner)->post(route('admin.backups.store'))->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post(route('admin.backups.store'))->assertSessionHasNoErrors();
        $this->artisan('backup:database', ['--waiting' => true])->assertSuccessful();

        expect(DatabaseBackup::query()->sole()->status)->toBe(BackupStatus::Done)
            ->and(DatabaseBackup::query()->sole()->requested_by)->toBe($this->owner->id);
    });

    it('does not leave one that was killed half way marked as running', function () {
        databaseBackupProcesses();
        $killed = DatabaseBackup::query()->create(['status' => BackupStatus::Running, 'started_at' => now()->subHour()]);

        $this->artisan('backup:database');

        expect($killed->refresh()->status)->toBe(BackupStatus::Failed)
            ->and(DatabaseBackup::newestGood())->not->toBeNull();
    });
});

describe('deleting old copies', function () {
    beforeEach(fn () => databaseBackupSettings());

    it('deletes copies past their days, never the newest three, and nothing that is not a backup', function () {
        $now = CarbonImmutable::now();

        foreach ([0, 1, 29, 31, 45, 400] as $days) {
            $this->r2->files[databaseBackupGood($now->subDays($days))->object_key] = 'copy';
        }

        $this->r2->files['database/notes.txt'] = 'not ours';
        $this->r2->files['database/2025/01/other-2025-01-01-000000Z.dump.enc'] = 'not ours';

        app(DeleteOldBackups::class)->handle($now);

        expect(array_keys($this->r2->files))->toEqualCanonicalizing([
            BackupKey::at($now), BackupKey::at($now->subDays(1)), BackupKey::at($now->subDays(29)),
            'database/notes.txt', 'database/2025/01/other-2025-01-01-000000Z.dump.enc',
        ])->and(DatabaseBackup::query()->kept()->count())->toBe(3);

        // Backups stopped long ago: the last three are all there is, so they stay.
        app(DeleteOldBackups::class)->handle($now->addYear());
        expect(DatabaseBackup::query()->kept()->count())->toBe(3);
    });

    it('happens after each good backup, and trouble with it does not make that backup a failed one', function () {
        databaseBackupProcesses();

        foreach ([1, 2, 3, 40] as $days) {
            $this->r2->files[databaseBackupGood(CarbonImmutable::now()->subDays($days))->object_key] = 'copy';
        }

        $this->r2->keepsEverything = true;
        $this->artisan('backup:database')->assertSuccessful();
        expect(DatabaseBackup::newestGood()?->bytes)->toBe(11)->and($this->r2->files)->toHaveCount(5);

        $this->r2->keepsEverything = false;
        $this->travel(1)->days();
        $this->artisan('backup:database')->assertSuccessful();
        expect($this->r2->files)->toHaveCount(5)
            ->not->toHaveKey(BackupKey::at(CarbonImmutable::now()->subDays(41)));
    });
});

describe('telling staff', function () {
    beforeEach(fn () => databaseBackupSettings());

    it('tells those who manage backups, by email and in the bell, when the last day has no good copy', function () {
        $manager = testPlatformStaff(PlatformRole::BackupManager);
        $other = testPlatformStaff(PlatformRole::OrderManager);
        databaseBackupGood(CarbonImmutable::now()->subHours(28));

        expect(app(CheckDatabaseBackups::class)->handle())->toBeTrue();

        Notification::assertSentTo([$this->owner, $manager], DatabaseBackupLate::class, fn (DatabaseBackupLate $notification, array $channels) => $channels === ['database', 'mail']);
        Notification::assertNotSentTo($other, DatabaseBackupLate::class);
    });

    it('says nothing when there is a recent copy, one is being made, or backups are off', function () {
        DatabaseBackup::query()->create(['status' => BackupStatus::Waiting]);
        expect(app(CheckDatabaseBackups::class)->handle())->toBeFalse();

        databaseBackupGood(CarbonImmutable::now()->subHours(4));
        expect(app(CheckDatabaseBackups::class)->handle())->toBeFalse();

        databaseBackupSettings([BackupSettings::ENABLED => false]);
        expect(app(CheckDatabaseBackups::class)->handle(CarbonImmutable::now()->addWeek()))->toBeFalse();

        Notification::assertNothingSent();
    });

    it('is worded in the bell and leads to the page', function () {
        $this->owner->notifications()->create([
            'id' => fake()->uuid(), 'type' => DatabaseBackupLate::class, 'data' => (new DatabaseBackupLate(null))->toArray($this->owner),
        ]);

        $row = app(RecentNotifications::class)->forUser($this->owner)[0];

        expect($row->title)->toBe(__('notification.events')['backup.late']['title'])
            ->and($row->href)->toBe(route('admin.backups.index'))
            ->and((string) (new DatabaseBackupLate(null))->toMail(new User)->render())->toContain(__('backups.late.never'));
    });
});

describe('a practice restore', function () {
    beforeEach(function () {
        databaseBackupSettings();
        // The restore into a database of its own is tried for real, against PostgreSQL, below the tests.
        config(['backup.restore_into_database' => false]);
        app()->instance(R2Manager::class, $this->r2 = new class extends DatabaseBackupFakeR2
        {
            public function fetchFile(array $credentials, string $key, string $path): void
            {
                file_put_contents($path, $this->files[$key]);
            }
        });
    });

    it('opens the newest copy it takes back out of the bucket, and says it is the file that was sent', function () {
        databaseBackupProcesses();
        $this->artisan('backup:database');
        Process::swap(new Factory);
        databaseBackupProcesses();

        $this->artisan('backup:restore-test')
            ->expectsOutputToContain('a full restore was not tried')
            ->assertSuccessful();

        Process::assertRan(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'pg_restore --file=/dev/null'));
    });

    it('fails when the copy in the bucket is not the one that was sent, or does not open', function (string $how) {
        databaseBackupProcesses();
        $this->artisan('backup:database');
        Process::swap(new Factory);

        if ($how === 'changed') {
            $this->r2->files[DatabaseBackup::newestGood()->object_key] = 'something else';
            databaseBackupProcesses();
        } else {
            databaseBackupProcesses('pg_restore');
        }

        $this->artisan('backup:restore-test')->assertFailed();
    })->with(['changed in the bucket' => 'changed', 'will not open' => 'broken']);

    it('says so when there is no backup to try', function () {
        $this->artisan('backup:restore-test')
            ->expectsOutputToContain('There is no backup to try')
            ->assertFailed();
    });
});
