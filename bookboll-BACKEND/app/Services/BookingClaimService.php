<?php
namespace App\Services;

use App\Models\{Booking, BookingClaim, User, Payment, Invoice};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Mail};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BookingClaimService
{
    public static function contact(array $data): ?array {
        if (empty($data['walk_in_channel'])) return null;
        if (!empty($data['customer_id'])) throw ValidationException::withMessages(['customer_id'=>'Choose a customer or a walk-in contact.']);
        $channel = $data['walk_in_channel'];
        $contact = trim((string) ($data['walk_in_contact'] ?? ''));
        if ($channel === 'email') {
            $contact = strtolower($contact);
            if (!filter_var($contact, FILTER_VALIDATE_EMAIL) || strlen($contact)>191 || str_ends_with($contact, '.local')) {
                throw ValidationException::withMessages(['walk_in_contact'=>'Enter a valid email address.']);
            }
        } else {
            $contact = preg_replace('/[\s().-]/', '', $contact);
            if (!preg_match('/^\+[1-9][0-9]{7,14}$/D', $contact)) throw ValidationException::withMessages(['walk_in_contact'=>'Include the country code, for example +974 1234 5678.']);
        }
        return compact('channel','contact');
    }

    public function create(Booking $booking, array $contact): array {
        $token = bin2hex(random_bytes(32));
        $claim = BookingClaim::create([...$contact, 'booking_id'=>$booking->id,
            'token_hash'=>hash('sha256',$token), 'expires_at'=>now()->addDays(2)]);
        return [$claim, $token];
    }

    public function deliver(BookingClaim $claim, string $token): array {
        $url = rtrim(config('preview.enabled') ? 'https://bookboll-marketplace-preview.up.railway.app' : config('booking_claims.url'), '/').'/claim-booking#token='.$token;
        // The copied Railway workspace deliberately never sends real messages.
        if (config('preview.enabled')) {
            $claim->update(['delivery_status'=>'preview']);
            return ['status'=>'preview','message'=>'Booking saved. Messaging is disabled in this preview.', 'preview_url'=>$url];
        }
        try {
            if ($claim->channel === 'email') {
                if (!app()->environment('testing') && in_array(config('mail.default'), ['log','array'])) throw new \RuntimeException('Mail delivery is not configured');
                Mail::to($claim->contact)->send(new \App\Mail\BookingClaimEmail($url));
            } else {
                $whatsapp = app(WhatsappService::class);
                $result = $whatsapp->sendTemplate($whatsapp->platformSender(), [
                    'to'=>$claim->contact, 'template'=>['name'=>config('booking_claims.whatsapp_template'), 'language'=>config('booking_claims.whatsapp_language')],
                    'variables'=>[$url], 'bodyText'=>'Booking claim invitation',
                ]);
                if (empty($result['ok'])) throw new \RuntimeException('Delivery not accepted');
            }
            $claim->update(['delivery_status'=>'sent']);
            return ['status'=>'sent','message'=>'Claim invitation sent.'];
        } catch (\Throwable $e) {
            // Never put the token, recipient or transport response into application logs.
            $claim->update(['delivery_status'=>'failed']);
            return ['status'=>'failed','message'=>'Booking saved, but the claim invitation could not be sent. Please retry from the booking.'];
        }
    }

    public function resend(Request $r, int $id) {
        $booking = Booking::findOrFail($id);
        abort_unless(\App\Support\AccessScope::canAccessBooking($r->user(),$booking),403);
        $token = bin2hex(random_bytes(32));
        $claim = DB::transaction(function () use ($booking,$token) {
            $claim = BookingClaim::where('booking_id',$booking->id)->lockForUpdate()->firstOrFail();
            $current = Booking::whereKey($booking->id)->lockForUpdate()->first();
            $this->available($current);
            abort_if($claim->claimed_at,409,'This booking is already claimed.');
            $claim->update(['token_hash'=>hash('sha256',$token),'expires_at'=>now()->addDays(2),'delivery_status'=>'pending']);
            return $claim;
        });
        return sendSuccess('Invitation updated', ['claim_delivery'=>$this->deliver($claim,$token)]);
    }

    private function active(string $token, bool $lock = false): BookingClaim {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $token), 404, 'This claim link is invalid.');
        $q = BookingClaim::where('token_hash',hash('sha256',$token));
        if ($lock) $q->lockForUpdate();
        $claim = $q->first();
        abort_unless($claim && !$claim->claimed_at && $claim->expires_at->isFuture(),410,'This claim link has expired or has already been used.');
        return $claim;
    }

    public function inspect(Request $r) {
        $claim = $this->active((string)$r->input('token'));
        $booking = $claim->booking;
        $this->available($booking);
        return sendSuccess('Booking invitation', ['channel'=>$claim->channel, 'contact'=>$claim->contact,
            'listing'=>$booking->listing?->name, 'venue'=>$booking->venue?->name,
            'date'=>substr((string)$booking->date,0,10), 'start_time'=>$booking->start_time,
            'end_time'=>$booking->end_time])->header('Cache-Control','no-store');
    }

    private function available(?Booking $booking): void {
        abort_unless($booking && $booking->user?->email === 'walkin@bookboll.local'
            && !in_array($booking->status,['cancelled','refunded']),409,'This booking is no longer available to claim.');
    }

    public function claim(Request $r) {
        $r->validate(['token'=>'required|string|size:64','name'=>'nullable|string|max:120']);
        return DB::transaction(function () use ($r) {
            $claim = $this->active($r->input('token'), true);
            $booking = Booking::whereKey($claim->booking_id)->lockForUpdate()->first();
            $this->available($booking);
            $authenticated = Auth::guard('sanctum')->user();
            $user = $authenticated ? User::whereKey($authenticated->id)->lockForUpdate()->first() : null;
            $issueToken = false;
            if (!$user && $claim->channel === 'email') {
                $user = User::where('email',$claim->contact)->lockForUpdate()->first();
                if ($user) {
                    // A booking link must never bypass privileged account authentication.
                    abort_unless($user->hasRole('customer') && $user->roles->every(fn($role)=>$role->name==='customer'),401,'Sign in to your account to claim this booking.');
                } else {
                    $name = trim((string)$r->input('name'));
                    if (!$name) throw ValidationException::withMessages(['name'=>'Enter your name to create your account.']);
                    $user = User::create(['name'=>$name,'email'=>$claim->contact,'password'=>null,'status'=>User::ACTIVE,
                        'marketing_email'=>false,'marketing_sms'=>false,'marketing_whatsapp'=>false]);
                    $user->assignRole('customer');
                }
                $issueToken = true;
            }
            abort_unless($user,401,'Sign in or create your account to claim this booking.');
            abort_unless($user->status === User::ACTIVE,403,'This account cannot claim bookings.');
            abort_if(config('preview.workspace') && !$user->workspace_access,403,'Copied accounts cannot claim workspace bookings.');
            if ($claim->channel === 'email') {
                abort_unless(strtolower($user->email) === $claim->contact,403,'Sign in using the email address on this invitation.');
                $user->email_verified_at ??= now();
            } else {
                // The link proves ownership of this number; login proves account ownership.
                $country = $user->country_id ? \App\Models\Country::find($user->country_id) : null;
                $phone = \App\Support\WhatsappRecipientNumber::normalize($user->phone, $country?->iso2);
                abort_if($phone && $phone !== substr($claim->contact,1),403,'Use an account with the phone number on this invitation.');
                $user->phone = $claim->contact;
            }
            $user->save();
            if (!$user->hasRole('customer')) $user->assignRole('customer');
            $oldUser = $booking->user_id;
            $booking->update(['user_id'=>$user->id]);
            Payment::where('booking_id',$booking->id)->where('user_id',$oldUser)->update(['user_id'=>$user->id]);
            Invoice::where('booking_id',$booking->id)->where('user_id',$oldUser)->update(['user_id'=>$user->id]);
            $claim->update(['claimed_at'=>now(),'claimed_by'=>$user->id]);
            $booking->history()->create(['action'=>'booking_claimed','user_id'=>$user->id,'description'=>'Walk-in booking claimed by the customer.']);
            return sendSuccess('Booking claimed', ['booking_id'=>$booking->id,
                ...($issueToken ? ['token'=>$user->createToken('bookboll-customer-login-api-token')->plainTextToken,'user'=>$user->fresh()] : [])])->header('Cache-Control','no-store');
        });
    }
}
