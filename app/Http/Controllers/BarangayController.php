<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Availability;
use App\Models\Feedback;
use App\Models\ResidentRequest;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class BarangayController extends Controller
{
    public const TYPES = [
        'Barangay Clearance',
        'Certificate of Residency',
        'Barangay Certificate',
        'First-Time Job Seeker',
        'Other Barangay Paper',
    ];

    public const STATUSES = ['Pending', 'Processing', 'Ready for pickup', 'Stand by', 'Released', 'Rejected'];

    private const CATEGORIES = ['Suggestion', 'Concern', 'Compliment', 'Question'];

    private const ANNOUNCEMENT_CATEGORIES = ['General', 'Advisory', 'Event', 'Service update', 'Emergency'];

    private function captain(): void
    {
        abort_unless(auth()->user()->isCaptain(), 403, 'Only the Barangay Captain can perform this action.');
    }

    public function welcome(): View
    {
        return view('pages.welcome');
    }

    public function home(): View
    {
        return view('pages.home', [
            'announcements' => $this->visibleAnnouncements()->with('author')->limit(4)->get(),
            'schedule' => Availability::with('official')->whereDate('day', today())->get(),
            'feedback' => Feedback::whereNull('archived_at')->latest()->limit(3)->get(),
            'pendingRequestCount' => auth()->user()?->isOfficial()
                ? ResidentRequest::whereNull('archived_at')->where('status', 'Pending')->count()
                : 0,
            'pendingResidentRequestArchiveCount' => auth()->user()?->isOfficial()
                ? ResidentRequest::whereNotNull('resident_archived_at')->whereNull('resident_archive_seen_at')->count()
                : 0,
        ]);
    }

    public function registerForm(): View
    {
        return view('pages.auth', ['mode' => 'register']);
    }

    public function register(Request $request): RedirectResponse
    {
        $request->merge(['username' => strtolower((string) $request->input('username'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'username' => ['required', 'regex:/^[a-z0-9_.]{4,20}$/', 'unique:users,username'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'address' => ['required', 'string', 'max:255'],
            'contact' => ['nullable', 'string', 'max:40'],
        ]);

        $data['name'] = trim(preg_replace('/\s+/u', ' ', $data['name']) ?? $data['name']);
        $data['address'] = trim(preg_replace('/\s+/u', ' ', $data['address']) ?? $data['address']);
        $normalizeIdentity = static fn (string $value): string => mb_strtolower(
            trim(preg_replace('/\s+/u', ' ', $value) ?? $value),
        );
        $normalizedName = $normalizeIdentity($data['name']);
        $normalizedAddress = $normalizeIdentity($data['address']);
        $duplicateResident = User::where('role', 'resident')
            ->get(['name', 'address'])
            ->contains(fn (User $resident): bool => $normalizeIdentity($resident->name) === $normalizedName
                && $normalizeIdentity((string) $resident->address) === $normalizedAddress);

        if ($duplicateResident) {
            throw ValidationException::withMessages([
                'name' => 'An account already exists for this name and home address. Please contact a barangay official for help accessing it.',
            ]);
        }

        $data['email'] = $data['username'].'@barangay.local';
        $data['role'] = 'resident';
        $data['is_approved'] = false;
        User::create($data);

        return redirect()->route('login')->with('success', 'Your account request was submitted. A barangay official must approve it before you can log in.');
    }

    public function loginForm(): View
    {
        return view('pages.auth', ['mode' => 'login']);
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('username', strtolower($credentials['username']))->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return back()->withErrors(['username' => 'Wrong username or password.'])->onlyInput('username');
        }

        if ($user->role === 'resident' && ! $user->is_approved) {
            return back()->withErrors(['username' => 'Your account is waiting for approval by a barangay official.'])->onlyInput('username');
        }

        auth()->login($user);
        $request->session()->regenerate();

        return redirect()->intended(route('home'));
    }

    public function logout(Request $request): RedirectResponse
    {
        auth()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }

    public function account(): View
    {
        return view('pages.account');
    }

    public function changePassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'old_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        if (! Hash::check($data['old_password'], $request->user()->password)) {
            return back()->withErrors(['old_password' => 'Current password is incorrect.']);
        }

        $request->user()->update(['password' => $data['new_password']]);

        return back()->with('success', 'Password changed.');
    }

    public function requestForm(): View
    {
        return view('pages.request-form', ['types' => self::TYPES]);
    }

    public function createRequest(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(self::TYPES)],
            'purpose' => ['required', 'string', 'max:2000'],
            'copies' => ['required', 'integer', 'min:1', 'max:5'],
            'pickup_date' => ['nullable', 'date', 'after_or_equal:today'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $attachment = $request->file('attachment');
        unset($data['attachment']);

        $attachmentPath = $attachment?->store('request-attachments', 'local');
        if ($attachment !== null && ! is_string($attachmentPath)) {
            throw ValidationException::withMessages(['attachment' => 'The file could not be saved. Please try again.']);
        }

        $reference = 'BR-'.now()->format('Ymd').'-'.strtoupper(Str::random(6));

        if ($attachmentPath !== null) {
            $data['attachment_path'] = $attachmentPath;
            $data['attachment_original_name'] = Str::limit(
                preg_replace('/[^A-Za-z0-9._-]/', '_', basename($attachment->getClientOriginalName())) ?: 'attachment',
                180,
                '',
            );
        }

        try {
            $residentRequest = DB::transaction(function () use ($data, $reference, $request): ResidentRequest {
                return ResidentRequest::create([
                    ...$data,
                    'reference' => $reference,
                    'user_id' => $request->user()->id,
                ]);
            });
        } catch (Throwable $exception) {
            if ($attachmentPath !== null) {
                Storage::disk('local')->delete($attachmentPath);
            }

            throw $exception;
        }

        return redirect()->route('requests')->with('success', 'Request sent. Reference: '.$residentRequest->reference);
    }

    public function requests(Request $request): View
    {
        $residentRequests = ResidentRequest::where('user_id', $request->user()->id)
            ->whereNull('resident_archived_at')
            ->with('statusChangedBy')
            ->latest()
            ->get();

        return view('pages.requests', [
            'rows' => $residentRequests,
        ]);
    }

    public function requestArchive(Request $request): View
    {
        $filters = array_merge([
            'category' => null,
            'from' => null,
            'to' => null,
            'search' => null,
        ], $request->validate([
            'category' => ['nullable', Rule::in(self::TYPES)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:100'],
        ]));

        $query = ResidentRequest::where('user_id', $request->user()->id)
            ->whereNotNull('resident_archived_at');

        if (! empty($filters['category'])) {
            $query->where('type', $filters['category']);
        }

        if (! empty($filters['from'])) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }

        if (! empty($filters['to'])) {
            $query->whereDate('created_at', '<=', $filters['to']);
        }

        if (! empty($filters['search'])) {
            $search = trim($filters['search']);
            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('reference', 'like', '%'.$search.'%')
                    ->orWhere('type', 'like', '%'.$search.'%');
            });
        }

        return view('pages.request-archive', [
            'rows' => $query
                ->with('statusChangedBy')
                ->latest('resident_archived_at')
                ->paginate(12)
                ->withQueryString(),
            'categories' => self::TYPES,
            'filters' => $filters,
        ]);
    }

    public function archiveOwnRequest(Request $request, ResidentRequest $residentRequest): RedirectResponse
    {
        abort_unless($residentRequest->user_id === $request->user()->id, 404);
        abort_if($residentRequest->resident_archived_at !== null, 404);

        $residentRequest->update([
            'resident_archived_at' => now(),
            'resident_archive_seen_at' => null,
        ]);

        return back()->with('success', 'Request moved to your archive. Barangay officials were notified.');
    }

    public function restoreOwnRequest(Request $request, ResidentRequest $residentRequest): RedirectResponse
    {
        abort_unless($residentRequest->user_id === $request->user()->id, 404);
        abort_if($residentRequest->resident_archived_at === null, 404);

        $residentRequest->update([
            'resident_archived_at' => null,
            'resident_archive_seen_at' => null,
        ]);

        return redirect()->route('requests')->with('success', 'Request returned to My requests.');
    }

    public function confirmRequestReceived(Request $request, ResidentRequest $residentRequest): RedirectResponse
    {
        abort_unless($residentRequest->user_id === $request->user()->id, 404);
        abort_unless(in_array($residentRequest->status, ['Ready for pickup', 'Stand by'], true), 403);
        abort_if($residentRequest->received_confirmed_at !== null, 404);

        $confirmedAt = now();
        $residentRequest->update([
            'status' => 'Released',
            'status_changed_by' => $request->user()->id,
            'status_changed_at' => $confirmedAt,
            'received_confirmed_at' => $confirmedAt,
            'archived_at' => $residentRequest->archived_at ?? $confirmedAt,
            'resident_archived_at' => $confirmedAt,
            'resident_archive_seen_at' => null,
        ]);

        return redirect()->route('requests.archive')->with('success', 'Receipt confirmed. The request is complete and stored in your archive.');
    }

    public function communityUpdates(): JsonResponse
    {
        return response()
            ->json(['version' => self::webUpdateVersion()])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    public static function webUpdateVersion(): string
    {
        $versions = [];

        foreach (['users', 'requests', 'announcements', 'feedback'] as $table) {
            $versions[$table] = DB::table($table)
                ->selectRaw('COUNT(*) as total, MAX(id) as latest_id, MAX(updated_at) as latest_update')
                ->first();
        }

        $versions['availability'] = DB::table('availability')
            ->orderBy('official_id')
            ->orderBy('day')
            ->get(['official_id', 'day', 'status', 'note']);

        return hash('sha256', json_encode($versions, JSON_THROW_ON_ERROR));
    }

    public function downloadRequestAttachment(ResidentRequest $residentRequest): StreamedResponse
    {
        $user = auth()->user();
        abort_unless($user->isOfficial() || $residentRequest->user_id === $user->id, 403);
        abort_if($residentRequest->attachment_path === null, 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($residentRequest->attachment_path), 404);

        $filename = $residentRequest->attachment_original_name ?: 'request-attachment';

        return $disk->download($residentRequest->attachment_path, basename($filename));
    }

    public function queue(Request $request): View
    {
        $filter = (string) $request->query('filter', 'open');
        if ($filter !== 'open' && $filter !== 'all' && ! in_array($filter, self::STATUSES, true)) {
            $filter = 'all';
        }
        $search = trim((string) $request->query('search', ''));
        $residentId = $request->validate(['resident' => ['nullable', 'integer', 'exists:users,id']])['resident'] ?? null;
        $applyFilter = static function (Builder $query) use ($filter): void {
            $query->whereNull('archived_at');
            if ($filter === 'open') {
                $query->whereIn('status', ['Pending', 'Processing', 'Ready for pickup', 'Stand by']);
            } elseif (in_array($filter, self::STATUSES, true)) {
                $query->where('status', $filter);
            }
        };

        if (! $residentId) {
            $residents = User::query()
                ->where('role', 'resident')
                ->whereHas('requests', $applyFilter)
                ->when($search !== '', fn (Builder $query) => $query->where('name', 'like', '%'.$search.'%'))
                ->orderBy('name')
                ->paginate(25)
                ->withQueryString();

            return view('pages.queue', [
                'residents' => $residents,
                'filter' => $filter,
                'search' => $search,
                'statuses' => self::STATUSES,
            ]);
        }

        $resident = User::where('role', 'resident')->findOrFail($residentId);
        $query = ResidentRequest::with('user', 'statusChangedBy')->where('user_id', $resident->id);
        $applyFilter($query);

        $rows = $query->orderByRaw("CASE status WHEN 'Pending' THEN 0 WHEN 'Processing' THEN 1 WHEN 'Ready for pickup' THEN 2 WHEN 'Stand by' THEN 3 ELSE 4 END")
            ->oldest()->get();

        return view('pages.queue', [
            'rows' => $rows,
            'resident' => $resident,
            'filter' => $filter,
            'search' => $search,
            'statuses' => self::STATUSES,
        ]);
    }

    public function updateRequest(Request $request, ResidentRequest $residentRequest): RedirectResponse
    {
        abort_if($residentRequest->archived_at !== null, 404);

        $allowedStatuses = $residentRequest->status === 'Released'
            ? ['Released']
            : array_values(array_diff(self::STATUSES, ['Released']));

        $data = $request->validate([
            'status' => ['required', Rule::in($allowedStatuses)],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($residentRequest->status !== $data['status']) {
            $data['status_changed_by'] = $request->user()->id;
            $data['status_changed_at'] = now();
        }

        $residentRequest->update($data);

        return back()->with('success', 'Request updated.');
    }

    public function announcements(): View
    {
        $query = auth()->user()?->isOfficial()
            ? Announcement::whereNull('archived_at')->orderByDesc('is_pinned')->latest()
            : $this->visibleAnnouncements();

        return view('pages.announcements', [
            'rows' => $query->with('author')->get(),
        ]);
    }

    public function showAnnouncement(Announcement $announcement): View
    {
        $isOfficial = auth()->user()?->isOfficial() ?? false;
        $isScheduled = ($announcement->starts_at === null || $announcement->starts_at->isPast())
            && ($announcement->ends_at === null || $announcement->ends_at->isFuture());

        abort_if(($announcement->archived_at !== null || ! $isScheduled) && ! $isOfficial, 404);

        return view('pages.announcement', ['a' => $announcement->load('author')]);
    }

    public function announcementForm(): View
    {
        return view('pages.announcement-form', [
            'announcement' => null,
            'categories' => self::ANNOUNCEMENT_CATEGORIES,
        ]);
    }

    public function editAnnouncement(Announcement $announcement): View
    {
        return view('pages.announcement-form', [
            'announcement' => $announcement,
            'categories' => self::ANNOUNCEMENT_CATEGORIES,
        ]);
    }

    public function createAnnouncement(Request $request): RedirectResponse
    {
        $data = $this->validatedAnnouncement($request);
        $photo = $request->file('photo');
        unset($data['photo']);

        if ($photo !== null) {
            $photoPath = $photo->store('announcements', 'public');
            if (! is_string($photoPath)) {
                throw ValidationException::withMessages(['photo' => 'The photo could not be saved. Please try again.']);
            }
            $data['photo'] = $photoPath;
        }

        $data['author_id'] = $request->user()->id;
        $announcement = Announcement::create($data);

        return redirect()->route('announcements.show', $announcement)->with('success', 'Announcement posted.');
    }

    public function updateAnnouncement(Request $request, Announcement $announcement): RedirectResponse
    {
        $data = $this->validatedAnnouncement($request);
        $photo = $request->file('photo');
        unset($data['photo']);
        $oldPhoto = $announcement->photo;

        if ($photo !== null) {
            $photoPath = $photo->store('announcements', 'public');
            if (! is_string($photoPath)) {
                throw ValidationException::withMessages(['photo' => 'The photo could not be saved. Please try again.']);
            }
            $data['photo'] = $photoPath;
        }

        $announcement->update($data);
        if ($photo !== null && $oldPhoto !== null) {
            Storage::disk('public')->delete($oldPhoto);
        }

        return redirect()->route('announcements.show', $announcement)->with('success', 'Announcement updated.');
    }

    public function toggleAnnouncementPin(Announcement $announcement): RedirectResponse
    {
        $announcement->update(['is_pinned' => ! $announcement->is_pinned]);

        return back()->with('success', $announcement->is_pinned ? 'Announcement pinned.' : 'Announcement unpinned.');
    }

    public function deleteAnnouncement(Announcement $announcement): RedirectResponse
    {
        if ($announcement->photo !== null) {
            Storage::disk('public')->delete($announcement->photo);
        }

        $announcement->delete();

        return redirect()->route('announcements')->with('success', 'Announcement deleted.');
    }

    public function feedback(): View
    {
        return view('pages.feedback', [
            'rows' => Feedback::with(['user', 'replier'])->whereNull('archived_at')->latest()->get(),
            'categories' => self::CATEGORIES,
        ]);
    }

    public function createFeedback(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(self::CATEGORIES)],
            'message' => ['required', 'string', 'max:4000'],
            'anonymous' => ['nullable', 'boolean'],
        ]);

        $data['user_id'] = $request->boolean('anonymous') ? null : $request->user()->id;
        Feedback::create($data);

        return back()->with('success', $data['user_id'] ? 'Feedback posted with your name.' : 'Feedback posted anonymously.');
    }

    public function replyFeedback(Request $request, Feedback $feedback): RedirectResponse
    {
        $data = $request->validate(['reply' => ['required', 'string', 'max:4000']]);
        $feedback->update([
            'reply' => $data['reply'],
            'replied_by' => $request->user()->id,
            'replied_at' => now(),
        ]);

        return back()->with('success', 'Response posted.');
    }

    public function availability(Request $request): View
    {
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('m'))
            ? (string) $request->query('m')
            : now()->format('Y-m');

        $rows = Availability::with('official')
            ->whereYear('day', substr($month, 0, 4))
            ->whereMonth('day', substr($month, 5, 2))
            ->orderBy('day')
            ->get();

        return view('pages.availability', [
            'rows' => $rows,
            'month' => $month,
            'officials' => User::where('role', 'official')->orderBy('position')->get(),
        ]);
    }

    public function setAvailability(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'day' => ['required', 'date', 'after_or_equal:today'],
            'status' => ['required', Rule::in(['available', 'limited', 'unavailable'])],
            'note' => ['nullable', 'string', 'max:255'],
            'official_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('role', 'official')],
        ]);

        $officialId = $request->user()->isCaptain() && $request->filled('official_id')
            ? (int) $data['official_id']
            : $request->user()->id;

        Availability::updateOrCreate(
            ['official_id' => $officialId, 'day' => $data['day']],
            ['status' => $data['status'], 'note' => $data['note'] ?? null],
        );

        return back()->with('success', 'Schedule saved.');
    }

    public function deleteAvailability(Availability $availability): RedirectResponse
    {
        abort_unless($availability->official_id === auth()->id() || auth()->user()->isCaptain(), 403);
        $availability->delete();

        return back()->with('success', 'Schedule entry removed.');
    }

    public function officials(): View
    {
        $this->captain();

        return view('pages.officials', [
            'rows' => User::where('role', 'official')->orderBy('position')->get(),
        ]);
    }

    public function addOfficial(Request $request): RedirectResponse
    {
        $this->captain();
        $request->merge(['username' => strtolower((string) $request->input('username'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'position' => ['required', 'string', 'max:120'],
            'username' => ['required', 'regex:/^[a-z0-9_.]{4,20}$/', 'unique:users,username'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $data['email'] = $data['username'].'@barangay.local';
        $data['role'] = 'official';
        $data['is_approved'] = true;
        User::create($data);

        return back()->with('success', 'Official account added.');
    }

    public function residentApprovals(): View
    {
        return view('pages.resident-approvals', [
            'residents' => User::where('role', 'resident')
                ->where('is_approved', false)
                ->oldest()
                ->get(),
        ]);
    }

    public function approveResident(User $user): RedirectResponse
    {
        abort_unless($user->role === 'resident', 404);

        if ($user->is_approved) {
            return back()->with('success', 'This resident account is already approved.');
        }

        $user->update(['is_approved' => true]);

        return back()->with('success', 'Resident account approved. The resident can now log in.');
    }

    public function denyResident(User $user): RedirectResponse
    {
        abort_unless($user->role === 'resident' && ! $user->is_approved, 404);

        $user->delete();

        return back()->with('success', 'Account request denied and pending account deleted.');
    }

    public function residentRequestNotifications(): View
    {
        abort_unless(auth()->user()->isOfficial(), 403);

        return view('pages.resident-request-notifications', [
            'rows' => ResidentRequest::whereNotNull('resident_archived_at')
                ->with('user')
                ->latest('resident_archived_at')
                ->get(),
            'unreviewedCount' => ResidentRequest::whereNotNull('resident_archived_at')
                ->whereNull('resident_archive_seen_at')
                ->count(),
        ]);
    }

    public function markResidentRequestNotificationsReviewed(): RedirectResponse
    {
        abort_unless(auth()->user()->isOfficial(), 403);

        ResidentRequest::whereNotNull('resident_archived_at')
            ->whereNull('resident_archive_seen_at')
            ->update(['resident_archive_seen_at' => now()]);

        return back()->with('success', 'Resident archive notifications marked as reviewed.');
    }

    public function archiveRecord(string $type, int $id): RedirectResponse
    {
        abort_unless(auth()->user()->isOfficial(), 403);
        $model = $this->archiveModel($type);
        $item = $model::findOrFail($id);
        $item->update(['archived_at' => now()]);

        return back()->with('success', ucfirst(rtrim($type, 's')).' archived.');
    }

    public function archived(Request $request, string $type): View
    {
        abort_unless(auth()->user()->isOfficial(), 403);
        $model = $this->archiveModel($type);

        if ($type === 'requests') {
            $filters = $request->validate([
                'resident' => ['nullable', 'integer', 'exists:users,id'],
                'search' => ['nullable', 'string', 'max:100'],
                'category' => ['nullable', Rule::in(self::TYPES)],
                'from' => ['nullable', 'date'],
                'to' => ['nullable', 'date', 'after_or_equal:from'],
            ]);

            if (empty($filters['resident'])) {
                $residents = User::query()
                    ->where('role', 'resident')
                    ->whereHas('requests', fn (Builder $query) => $query->whereNotNull('archived_at')->orWhere('status', 'Pending'))
                    ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where('name', 'like', '%'.trim($search).'%'))
                    ->withCount(['requests as has_new_requests' => fn (Builder $query) => $query->where('status', 'Pending')])
                    ->orderBy('name')
                    ->paginate(20)
                    ->withQueryString();

                return view('pages.archived', ['type' => $type, 'residents' => $residents, 'filters' => $filters]);
            }

            $resident = User::where('role', 'resident')->findOrFail($filters['resident']);
            $rows = ResidentRequest::with('user')
                ->where('user_id', $resident->id)
                ->where(fn (Builder $query) => $query->whereNotNull('archived_at')->orWhere('status', 'Pending'))
                ->when($filters['search'] ?? null, function (Builder $query, string $search): void {
                    $search = trim($search);
                    $query->where(fn (Builder $builder) => $builder
                        ->where('reference', 'like', '%'.$search.'%')
                        ->orWhere('type', 'like', '%'.$search.'%')
                        ->orWhere('purpose', 'like', '%'.$search.'%'));
                })
                ->when($filters['category'] ?? null, fn (Builder $query, string $category) => $query->where('type', $category))
                ->when($filters['from'] ?? null, fn (Builder $query, string $date) => $query->whereDate('created_at', '>=', $date))
                ->when($filters['to'] ?? null, fn (Builder $query, string $date) => $query->whereDate('created_at', '<=', $date))
                ->latest('archived_at')
                ->paginate(15)
                ->withQueryString();

            return view('pages.archived', [
                'type' => $type,
                'resident' => $resident,
                'rows' => $rows,
                'filters' => $filters,
                'categories' => self::TYPES,
            ]);
        }

        $rows = $model::whereNotNull('archived_at')->latest('archived_at')->get();
        return view('pages.archived', ['type' => $type, 'rows' => $rows]);
    }

    public function restoreRecord(string $type, int $id): RedirectResponse
    {
        abort_unless(auth()->user()->isOfficial(), 403);
        $model = $this->archiveModel($type);
        $model::findOrFail($id)->update(['archived_at' => null]);

        return back()->with('success', 'Record restored.');
    }

    public function resetForm(): View
    {
        $this->captain();

        return view('pages.reset', [
            'counts' => [
                'requests' => ResidentRequest::count(),
                'announcements' => Announcement::count(),
                'feedback' => Feedback::count(),
                'availability' => Availability::count(),
                'residents' => User::where('role', 'resident')->count(),
            ],
        ]);
    }

    public function resetSystem(Request $request): RedirectResponse
    {
        $this->captain();
        $data = $request->validate([
            'targets' => ['required', 'array', 'min:1'],
            'targets.*' => ['required', Rule::in(['requests', 'announcements', 'feedback', 'availability', 'residents'])],
            'confirm' => ['required', 'in:RESET'],
            'password' => ['required', 'string'],
        ]);

        if (! Hash::check($data['password'], $request->user()->password)) {
            return back()->withErrors(['password' => 'Your password is incorrect.']);
        }

        DB::transaction(function () use ($data): void {
            if (in_array('requests', $data['targets'], true)) {
                foreach (ResidentRequest::whereNotNull('attachment_path')->cursor() as $residentRequest) {
                    Storage::disk('local')->delete($residentRequest->attachment_path);
                }
                ResidentRequest::query()->delete();
            }

            if (in_array('announcements', $data['targets'], true)) {
                foreach (Announcement::whereNotNull('photo')->cursor() as $announcement) {
                    Storage::disk('public')->delete($announcement->photo);
                }
                Announcement::query()->delete();
            }

            if (in_array('feedback', $data['targets'], true)) {
                Feedback::query()->delete();
            }

            if (in_array('availability', $data['targets'], true)) {
                Availability::query()->delete();
            }

            if (in_array('residents', $data['targets'], true)) {
                User::where('role', 'resident')->delete();
            }
        });

        return redirect()->route('home')->with('success', 'Selected system data was cleared.');
    }

    /** @return Builder<Announcement> */
    private function visibleAnnouncements(): Builder
    {
        return Announcement::whereNull('archived_at')
            ->where(function (Builder $query): void {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function (Builder $query): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>=', now());
            })
            ->orderByDesc('is_pinned')
            ->latest();
    }

    /** @return array{title: string, body: string, category: string, starts_at: string|null, ends_at: string|null, photo?: mixed} */
    private function validatedAnnouncement(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'body' => ['required', 'string', 'max:10000'],
            'category' => ['required', Rule::in(self::ANNOUNCEMENT_CATEGORIES)],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        foreach (['starts_at', 'ends_at'] as $field) {
            if (! empty($data[$field])) {
                $data[$field] = Carbon::parse($data[$field], 'Asia/Manila')
                    ->utc()
                    ->toDateTimeString();
            }
        }

        if (! empty($data['starts_at']) && ! empty($data['ends_at'])
            && Carbon::parse($data['ends_at'])->lessThanOrEqualTo(Carbon::parse($data['starts_at']))) {
            throw ValidationException::withMessages(['ends_at' => 'The end date must be after the start date.']);
        }

        return $data;
    }

    /** @return class-string<Announcement|Feedback|ResidentRequest> */
    private function archiveModel(string $type): string
    {
        return match ($type) {
            'requests' => ResidentRequest::class,
            'announcements' => Announcement::class,
            'feedback' => Feedback::class,
            default => abort(404),
        };
    }

}
