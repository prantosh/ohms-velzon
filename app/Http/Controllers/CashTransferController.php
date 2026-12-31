<?php

namespace App\Http\Controllers;

use App\Models\CashTransfer;
use App\Models\User;
use App\Models\UserMessage;
use App\Services\AuditService;
use App\Services\CashInHandService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Cash borrowed from a colleague, always exactly what the borrower is short
 * for doctor payments (dues minus cash in hand) -- never more, never less.
 * The user who needs cash asks; the colleague
 * hands it over and accepts, and only then do both cash-in-hand balances move.
 * It is the organisation's cash changing drawers, so there is nothing to
 * repay. An accepted transfer is never edited -- a mistake is corrected by
 * asking for the cash back (a new transfer in the other direction).
 *
 * A request is only valid on the day it was made, because cash in hand starts
 * from 0 every day.
 */
class CashTransferController extends Controller
{
    private const MODULE_CODE = 'CASH_TRANSFER';

    private const STAFF_ROLES = ['Admin', 'Supervisor', 'Employee'];

    private function ensureStaff(): void
    {
        abort_unless(
            in_array(optional(Auth::user())->role, self::STAFF_ROLES, true),
            403,
            'Only staff can access Cash Transfers.'
        );
    }

    public function index()
    {
        $this->ensureStaff();

        $isAdmin = Auth::user()->role === 'Admin';

        $employees = $isAdmin
            ? User::whereIn('role', self::STAFF_ROLES)
                ->where('is_test_user', (bool) Auth::user()->is_test_user)
                ->orderBy('name')
                ->get(['id', 'name'])
            : collect();

        return view('apps-cash-transfer', compact('isAdmin', 'employees'));
    }

    /* Every employee's transfers, for the Admin. */
    public function history(Request $request)
    {
        abort_unless(optional(Auth::user())->role === 'Admin', 403, 'Only an Admin can see all transfers.');

        $request->validate([
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date',
            'user_id' => 'nullable|integer',
            'status' => 'nullable|in:REQUESTED,ACCEPTED,REJECTED,CANCELLED,EXPIRED',
        ]);

        $today = now()->toDateString();

        // Test users' transfers stay out of the real list, and vice versa.
        $userIds = User::where('is_test_user', (bool) Auth::user()->is_test_user)->pluck('id');

        $query = CashTransfer::whereIn('to_user_id', $userIds);

        if ($request->filled('from_date')) {
            $query->whereDate('transfer_date', '>=', $request->from_date);
        }

        if ($request->filled('to_date')) {
            $query->whereDate('transfer_date', '<=', $request->to_date);
        }

        if ($request->filled('user_id')) {
            $userId = (int) $request->user_id;
            $query->where(fn($q) => $q->where('from_user_id', $userId)->orWhere('to_user_id', $userId));
        }

        // EXPIRED is not stored: it is a request left open from an earlier day.
        if ($request->status === 'EXPIRED') {
            $query->where('status', 'REQUESTED')->whereDate('transfer_date', '<', $today);
        } elseif ($request->status === 'REQUESTED') {
            $query->where('status', 'REQUESTED')->whereDate('transfer_date', $today);
        } elseif ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $page = $query->orderByDesc('id')->paginate(25);
        $names = User::pluck('name', 'id');

        return response()->json([
            'status' => true,
            'transfers' => collect($page->items())->map(fn($t) => [
                'transfer_no' => $t->transfer_no,
                'date' => $t->transfer_date->format('d-m-Y'),
                'from_name' => $names[$t->from_user_id] ?? '-',
                'to_name' => $names[$t->to_user_id] ?? '-',
                'amount' => $t->amount,
                'status' => $this->displayStatus($t),
                'responded_at' => optional($t->responded_at)->format('d-m-Y h:i A'),
                'is_return' => (bool) $t->return_of_id,
                'note' => $t->note,
            ]),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ]);
    }

    public function data()
    {
        $this->ensureStaff();

        $me = (int) Auth::id();
        app(CashInHandService::class)->ensureFreshForToday($me);

        $owed = app(DoctorPayableByUserController::class)->pendingBalancesByUser();
        $today = now()->toDateString();

        $colleagues = User::whereIn('role', self::STAFF_ROLES)
            ->where('id', '!=', $me)
            ->where('is_test_user', (bool) Auth::user()->is_test_user)
            ->orderBy('name')
            ->get(['id', 'name', 'cash_in_hand', 'cash_in_hand_date'])
            ->map(fn($u) => [
                'id' => $u->id,
                'name' => $u->name,
                // A balance left over from an earlier day counts as 0.
                'available' => substr((string) $u->cash_in_hand_date, 0, 10) === $today
                    ? max(0, round((float) $u->cash_in_hand - ($owed[$u->id] ?? 0), 2))
                    : 0,
            ]);

        $names = User::pluck('name', 'id');

        $transfers = CashTransfer::where(fn($q) => $q->where('from_user_id', $me)->orWhere('to_user_id', $me))
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(function ($t) use ($me, $names, $today) {
                $date = $t->transfer_date->toDateString();
                $status = $this->displayStatus($t);
                $giving = (int) $t->from_user_id === $me;

                return [
                    'id' => $t->id,
                    'transfer_no' => $t->transfer_no,
                    'date' => $t->transfer_date->format('d-m-Y'),
                    'is_today' => $date === $today,
                    'giving' => $giving,
                    'other_name' => $names[$giving ? $t->to_user_id : $t->from_user_id] ?? '-',
                    'amount' => $t->amount,
                    'status' => $status,
                    'is_return' => (bool) $t->return_of_id,
                    'note' => $t->note,
                ];
            });

        return response()->json([
            'status' => true,
            'cash_in_hand' => $this->cashInHand($me),
            'available' => max(0, round($this->cashInHand($me) - ($owed[$me] ?? 0), 2)),
            'doctor_due' => round((float) ($owed[$me] ?? 0), 2),
            'shortfall' => max(0, round(($owed[$me] ?? 0) - $this->cashInHand($me), 2)),
            'colleagues' => $colleagues,
            'transfers' => $transfers,
        ]);
    }

    /* Ask a colleague for cash. */
    public function store(Request $request)
    {
        $this->ensureStaff();

        $request->validate([
            'from_user_id' => 'required|integer|exists:users,id',
            'amount' => 'required|numeric|min:0.01',
            'note' => 'nullable|string|max:255',
        ]);

        $me = (int) Auth::id();
        $from = User::findOrFail($request->from_user_id);
        $amount = round((float) $request->amount, 2);

        if ($from->id === $me || !in_array($from->role, self::STAFF_ROLES, true)) {
            return $this->fail('Choose a colleague to borrow from.');
        }

        $shortfall = $this->shortfall($me);

        if ($shortfall <= 0) {
            return $this->fail('You have enough cash for your doctor payments. There is nothing to borrow.');
        }

        // The screen fills this in; a different figure means it is out of date.
        if (abs($amount - $shortfall) > 0.004) {
            return $this->fail('You can borrow exactly ₹' . number_format($shortfall, 2) . '. Refresh the page and try again.');
        }

        // Two open requests could both be accepted and lend twice the need.
        $waiting = CashTransfer::where('to_user_id', $me)
            ->whereNull('return_of_id')
            ->where('status', 'REQUESTED')
            ->whereDate('transfer_date', now()->toDateString())
            ->exists();

        if ($waiting) {
            return $this->fail('You already have a request waiting. Cancel it before asking someone else.');
        }

        $available = $this->availableToGive($from->id);

        if ($amount - $available > 0.004) {
            return $this->fail($from->name . ' can give at most ₹' . number_format($available, 2) . ' right now.');
        }

        return $this->createRequest($from->id, $me, $amount, $request->note);
    }

    /* The giver asks for an accepted transfer back (it was a mistake). */
    public function requestReturn($id)
    {
        $this->ensureStaff();

        $original = CashTransfer::where('id', $id)
            ->where('from_user_id', Auth::id())
            ->where('status', 'ACCEPTED')
            ->whereNull('return_of_id')
            ->whereDate('transfer_date', now()->toDateString())
            ->first();

        if (!$original) {
            return $this->fail('Only a transfer you gave today can be asked back.');
        }

        if (CashTransfer::where('return_of_id', $original->id)->whereIn('status', ['REQUESTED', 'ACCEPTED'])->exists()) {
            return $this->fail('A return has already been asked for this transfer.');
        }

        return $this->createRequest(
            (int) $original->to_user_id,
            (int) $original->from_user_id,
            (float) $original->amount,
            'Return of ' . $original->transfer_no,
            $original->id
        );
    }

    /* The giver has handed over the cash. */
    public function accept($id, AuditService $auditService)
    {
        $this->ensureStaff();

        $transfer = CashTransfer::where('id', $id)
            ->where('from_user_id', Auth::id())
            ->where('status', 'REQUESTED')
            ->first();

        if (!$transfer) {
            return $this->fail('This request is no longer open.');
        }

        if ($transfer->transfer_date->toDateString() !== now()->toDateString()) {
            return $this->fail('This request has expired. Ask for a new one.');
        }

        // The need may have changed since the request (a new collection or a
        // payment). The request is then closed, not accepted for a wrong sum.
        if (!$transfer->return_of_id && abs($transfer->amount - $this->shortfall((int) $transfer->to_user_id)) > 0.004) {

            CashTransfer::where('id', $transfer->id)
                ->where('status', 'REQUESTED')
                ->update(['status' => 'CANCELLED', 'responded_at' => now()]);

            $this->clearMessage($transfer->id);

            return $this->fail('The amount needed has changed, so this request is cancelled. Do not hand over the cash; ask your colleague to send a new request.');
        }

        // Claim the request first, in one statement, so a double click or a
        // second tab cannot move the cash twice.
        $claimed = CashTransfer::where('id', $transfer->id)
            ->where('status', 'REQUESTED')
            ->update(['status' => 'ACCEPTED', 'responded_at' => now()]);

        if (!$claimed) {
            return $this->fail('This request is no longer open.');
        }

        // A return gives back cash just received, so it is limited only by
        // what is in the drawer, not by the holder's own doctor dues.
        $keep = $transfer->return_of_id
            ? 0
            : app(DoctorPayableByUserController::class)->pendingBalanceForUser($transfer->from_user_id);

        $moved = app(CashInHandService::class)->transfer(
            (int) $transfer->from_user_id,
            (int) $transfer->to_user_id,
            $transfer->amount,
            $keep
        );

        if (!$moved) {
            CashTransfer::where('id', $transfer->id)->update(['status' => 'REQUESTED', 'responded_at' => null]);

            $limit = max(0, round($this->cashInHand((int) $transfer->from_user_id) - $keep, 2));

            return $this->fail('You can give at most ₹' . number_format($limit, 2) . ' right now.');
        }

        $transfer->refresh();

        $this->clearMessage($transfer->id);
        $this->notifyRequester($transfer, true);

        $auditService->logCreate(
            self::MODULE_CODE,
            $transfer,
            $transfer->only($transfer->getFillable()),
            'Cash transfer accepted'
        );

        return response()->json(['status' => true, 'message' => $transfer->transfer_no . ' accepted.']);
    }

    /* The giver declines. */
    public function reject($id)
    {
        return $this->close($id, 'from_user_id', 'REJECTED', 'Request declined.');
    }

    /* The requester withdraws. */
    public function cancel($id)
    {
        return $this->close($id, 'to_user_id', 'CANCELLED', 'Request cancelled.');
    }

    private function close($id, string $ownerColumn, string $status, string $message)
    {
        $this->ensureStaff();

        $updated = CashTransfer::where('id', $id)
            ->where($ownerColumn, Auth::id())
            ->where('status', 'REQUESTED')
            ->update(['status' => $status, 'responded_at' => now()]);

        if ($updated) {
            $this->clearMessage((int) $id);

            // Cancelling is the requester's own action, so only a decline is news.
            if ($status === 'REJECTED') {
                $this->notifyRequester(CashTransfer::findOrFail($id), false);
            }
        }

        return $updated
            ? response()->json(['status' => true, 'message' => $message])
            : $this->fail('This request is no longer open.');
    }

    private function createRequest(int $fromId, int $toId, float $amount, ?string $note, ?int $returnOfId = null)
    {
        $open = CashTransfer::where('from_user_id', $fromId)
            ->where('to_user_id', $toId)
            ->where('status', 'REQUESTED')
            ->whereDate('transfer_date', now()->toDateString())
            ->exists();

        if ($open) {
            return $this->fail('A request to this colleague is already waiting.');
        }

        $transfer = CashTransfer::create([
            'from_user_id' => $fromId,
            'to_user_id' => $toId,
            'amount' => $amount,
            'transfer_date' => now()->toDateString(),
            'status' => 'REQUESTED',
            'return_of_id' => $returnOfId,
            'note' => $note ? trim($note) : null,
        ]);

        $transfer->transfer_no = 'CTR/' . Carbon::now()->format('my') . '/' . str_pad((string) $transfer->id, 6, '0', STR_PAD_LEFT);
        $transfer->save();

        $this->notifyGiver($transfer);

        return response()->json(['status' => true, 'message' => 'Request ' . $transfer->transfer_no . ' sent.']);
    }

    /* Pop-up and bell message for the colleague who has to accept. */
    private function notifyGiver(CashTransfer $transfer): void
    {
        // A failure here must not lose the request itself.
        try {
            $returning = (bool) $transfer->return_of_id;

            UserMessage::create([
                'user_id' => $transfer->from_user_id,
                'type' => UserMessage::TYPE_CASH_REQUEST,
                'title' => $returning ? 'Cash asked back' : 'Cash transfer request',
                'message' => Auth::user()->name
                    . ($returning ? ' asks you to give back ₹' : ' asks you for ₹')
                    . number_format($transfer->amount, 2)
                    . ' (' . $transfer->transfer_no . ').'
                    . ($transfer->note ? ' Note: ' . $transfer->note . '.' : '')
                    . ' Hand over the cash and press Accept today.',
                'link' => $this->messageLink($transfer->id),
            ]);
        } catch (\Exception $e) {
            Log::error($e);
        }
    }

    /* Pop-up and bell message telling the requester what the colleague did. */
    private function notifyRequester(CashTransfer $transfer, bool $accepted): void
    {
        // A failure here must not undo the accept or decline.
        try {
            UserMessage::create([
                'user_id' => $transfer->to_user_id,
                'type' => UserMessage::TYPE_CASH_RESPONSE,
                'title' => $accepted ? 'Cash request accepted' : 'Cash request declined',
                'message' => Auth::user()->name
                    . ($accepted ? ' accepted' : ' declined')
                    . ' your request for ₹' . number_format($transfer->amount, 2)
                    . ' (' . $transfer->transfer_no . ').'
                    . ($accepted ? ' It is now added to your cash in hand.' : ' No cash was moved.'),
                'link' => url('/cash-transfer') . '?result=' . $transfer->id,
            ]);
        } catch (\Exception $e) {
            Log::error($e);
        }
    }

    /* A request that has been dealt with should stop popping up. */
    private function clearMessage(int $transferId): void
    {
        UserMessage::where('type', UserMessage::TYPE_CASH_REQUEST)
            ->where('link', $this->messageLink($transferId))
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    private function messageLink(int $transferId): string
    {
        return url('/cash-transfer') . '?request=' . $transferId;
    }

    /* A request is only good on the day it was made. */
    private function displayStatus(CashTransfer $t): string
    {
        return $t->status === 'REQUESTED' && $t->transfer_date->toDateString() !== now()->toDateString()
            ? 'EXPIRED'
            : $t->status;
    }

    private function cashInHand(int $userId): float
    {
        app(CashInHandService::class)->ensureFreshForToday($userId);

        return round((float) DB::table('users')->where('id', $userId)->value('cash_in_hand'), 2);
    }

    /* What this user still needs to pay their own doctors. */
    private function shortfall(int $userId): float
    {
        $owed = app(DoctorPayableByUserController::class)->pendingBalanceForUser($userId);

        return max(0, round($owed - $this->cashInHand($userId), 2));
    }

    /* Cash in hand less what this user still owes their own doctors. */
    private function availableToGive(int $userId): float
    {
        $owed = app(DoctorPayableByUserController::class)->pendingBalanceForUser($userId);

        return max(0, round($this->cashInHand($userId) - $owed, 2));
    }

    private function fail(string $message)
    {
        return response()->json(['status' => false, 'message' => $message], 422);
    }
}
