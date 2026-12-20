<?php

namespace App\Services;

use App\Models\{Business, ClassProgram, Listing, Venue};
use App\Support\{CommissionPolicy, MarketSettings, MembershipListingPolicy, ServiceRuleOverrides};
use Illuminate\Support\Facades\DB;

/** Called inside the same transaction as a reviewed fee edit.
 * Compare the actual checkout percentages, including inherited rates and zeroes.
 * A change to the source alone is not a change to the commercial agreement. */
final class CommissionAgreements
{
    private const FIELDS = ['commission_rate','marketplace_commission_rate','website_commission_rate',
        'collection_commission_rate','membership_collection_commission_rate'];

    public static function item(Listing|ClassProgram $item, array $attributes): ?self
    {
        if (!array_intersect(self::FIELDS,array_keys($attributes))) return null;
        return new self($item instanceof Listing ? 'listing' : 'membership',$item->id);
    }

    private array $before;

    public function __construct(private string $scope, private int $id)
    {
        $this->before = $this->rates();
    }

    private function rates(array $proposal = []): array
    {
        app(MarketSettings::class)->clear();
        $result = [];
        $venues = Venue::with('city')
            ->when($this->scope === 'venue',fn ($q) => $q->whereKey($this->id))
            ->when($this->scope === 'city',fn ($q) => $q->where('city_id',$this->id))
            ->when($this->scope === 'country',fn ($q) => $q->where(fn ($v) => $v->where('country_id',$this->id)
                ->orWhereHas('city',fn ($c)=>$c->where('country_id',$this->id))->orWhereNull('country_id')))
            ->when($this->scope === 'business',fn ($q) => $q->where(fn ($v) => $v->where('business_id',$this->id)->orWhereNull('business_id')))
            ->when(in_array($this->scope,['membership','listing']),fn ($q)=>$q->whereKey(
                ($this->scope === 'listing' ? Listing::class : ClassProgram::class)::whereKey($this->id)->value('venue_id') ?? 0))
            ->get()->keyBy('id');
        $owners = $venues->map(fn ($venue)=>ServiceRuleOverrides::businessOf($venue));
        foreach (['listing'=>Listing::class,'membership'=>ClassProgram::class] as $type=>$model) {
            if (in_array($this->scope,['membership','listing']) && $type !== $this->scope) continue;
            $booking = $type === 'listing';
            $items = $model::where(function ($q) use ($venues,$booking) {
                $q->whereIn('venue_id',$venues->keys());
                if (!$booking && !in_array($this->scope,['venue','city'])) $q->orWhereNull('venue_id');
            })->when($type === $this->scope,fn ($q)=>$q->whereKey($this->id))->orderBy('id')->cursor();
            foreach ($items as $item) {
                $venue = $venues->get($item->venue_id);
                $item->setRelation('venue',$venue);
                $owner = $booking ? $owners->get($item->venue_id) : MembershipListingPolicy::business($item);
                if (!$owner || ($this->scope === 'business' && $owner->id !== $this->id)) continue;
                // The isolated preview rehearsal applies proposed overrides only
                // to the loaded copies. No model is saved or fee changed.
                if ($proposal) {
                    $owner->forceFill($proposal['business'][$owner->id] ?? []);
                    if ($venue) $venue->forceFill($proposal['venue'][$venue->id] ?? []);
                    $item->forceFill($proposal[$type][$item->id] ?? []);
                }
                $title = ($booking ? 'Booking' : 'Membership').' #'.$item->id.' · '.$item->name;
                if ($venue) $title .= ' · '.$venue->name;
                foreach (['marketplace'=>'Marketplace','website'=>'Provider website','collection'=>'Payment link'] as $channel=>$label) {
                    $fee = $booking ? CommissionPolicy::resolve($item,$channel === 'website' ? 'site' : $channel,$owner)
                        : CommissionPolicy::membershipRate($item,$channel,$owner);
                    $key = $type.'/'.$item->id.'/'.$channel;
                    $result[$owner->id][$key] = ['title'=>$title,'channel'=>$label,'rate'=>$fee['rate']];
                }
            }
        }
        return $result;
    }

    public function finish(int $editor, array $proposal = [], string $workspace = 'main'): void
    {
        if ($proposal || $workspace !== 'main') {
            abort_unless(config('preview.workspace') && preg_match('/^test-[a-f0-9]{32}$/D',$workspace),403);
        }
        foreach ($this->rates($proposal) as $business=>$items) {
            $diff = [];
            foreach ($items as $key=>$item) {
                $before = $this->before[$business][$key]['rate'] ?? null;
                if ($before !== null && $before !== $item['rate']) $diff[$key] = $item + ['before'=>$before];
            }
            if ($diff || $proposal) self::publish($business,$editor,$diff,$workspace);
        }
    }

    private static function publish(int $business, int $editor, array $diff, string $workspace): void
    {
        $stream = ['workspace'=>$workspace.'/fees/'.$business,'document'=>'provider'];
        Business::lockForUpdate()->findOrFail($business);
        $previous = DB::table('platform_policies')->where($stream)->orderByDesc('version')->lockForUpdate()->first();
        $pending = [];
        if ($previous !== null && !DB::table('policy_agreements')->where(['policy_id'=>$previous->id,'subject_id'=>$business])->exists()) {
            $pending = json_decode($previous->content,true)['changes'];
        }
        if ($workspace !== 'main') {
            // Rehearsals are alternative proposals against the unchanged database.
            // Returning to those prices must also clear an unsigned proposal.
            if ($pending == $diff) return;
            $pending = [];
        }
        // Keep still-unseen changes together. Reverting an unsigned edit removes
        // that line, even when the same rate has been changed more than once.
        foreach ($diff as $key=>$row) {
            $row['before'] = $pending[$key]['before'] ?? $row['before'];
            if ((float)$row['before'] === $row['rate']) unset($pending[$key]);
            else $pending[$key] = $row;
        }
        $sections = [];
        $lines = [];
        foreach ($pending as $row) {
            $lines[$row['title']][] = $row['channel'].' · '.$row['before'].'% → '.$row['rate'].'%';
        }
        foreach ($lines as $title=>$rates) $sections[] = ['title'=>$title,'en'=>implode("\n",$rates)];
        $count = count($sections);
        $summary = $count === 1 ? $sections[0]['title']."\n".$sections[0]['en']
            : 'New commission rates for '.$count.' listings. Review the changes before accepting.';
        $now = now('UTC');
        DB::table('platform_policies')->insert($stream+[
            'version'=>($previous->version ?? 0)+1,'editor_id'=>$editor,'publisher_id'=>$editor,
            'effective_at'=>$now,'created_at'=>$now,'updated_at'=>$now,
            'content'=>json_encode(['label'=>'Commission rates','summary'=>$summary,'changes'=>$pending],JSON_THROW_ON_ERROR),
            'snapshot'=>json_encode($sections,JSON_THROW_ON_ERROR),
        ]);
    }
}
