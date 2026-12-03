<?php
use App\Support\PreviewWhatsappRecipient;
use App\Support\WhatsappRecipientNumber;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $connection = config('database.connections.'.config('database.default'));
    $connection['prefix'] = 'qa_wa_'.bin2hex(random_bytes(4)).'_';
    if ($connection['driver']==='sqlite') $connection['database']=':memory:';
    config(['database.connections.wa_test'=>$connection, 'database.default'=>'wa_test', 'preview.enabled'=>true,'preview.workspace'=>true]);
    foreach (['preview_import_marker','whatsapp_outbound','users','countries','businesses'] as $table) {
        Schema::create($table, function(Blueprint $t) use ($table) {
            $t->id();
            foreach (match ($table) {
                'users'=>['country_id','phone'], 'countries'=>['iso2','phone_code'], 'businesses'=>['owner_id','country_id'],
                'whatsapp_outbound'=>['customer_id','campaign_id','created_at','to_number'], default=>[]
            } as $column) $t->string($column)->nullable();
        });
    }
    DB::table('preview_import_marker')->insert(['id'=>1]);
    DB::table('whatsapp_outbound')->insert([
        ['id'=>1,'customer_id'=>null,'campaign_id'=>null,'created_at'=>'2026-10-29 13:10:44','to_number'=>'971500000001'],
        ['id'=>432,'customer_id'=>37437,'campaign_id'=>11,'created_at'=>'2026-11-02 21:23:06','to_number'=>'971500000432'],
        ['id'=>868,'customer_id'=>32226,'campaign_id'=>15,'created_at'=>'2026-11-03 16:45:50','to_number'=>'971500000868'],
    ]);
    DB::table('countries')->insert([['id'=>1,'iso2'=>'QA','phone_code'=>'974'],['id'=>2,'iso2'=>'AE','phone_code'=>'971']]);
    DB::table('users')->insert([['id'=>7,'country_id'=>1,'phone'=>'5000 0123'],['id'=>8,'country_id'=>2,'phone'=>'+971500000009']]);
});

afterEach(function () {
    if (preg_match('/^qa_wa_[a-f0-9]{8}_$/D',(string)config('database.connections.wa_test.prefix'))) {
        foreach (['preview_import_marker','whatsapp_outbound','users','countries','businesses'] as $table) Schema::connection('wa_test')->dropIfExists($table);
    }
});

it('labels only anonymized history in the identified preview import and leaves international history intact', function () {
    $rows=[
        ['id'=>868,'to_number'=>'971500000868','customer_id'=>null],
        ['id'=>867,'to_number'=>'971500000867','customer_id'=>8],
        ['id'=>866,'to_number'=>'971500001234','customer_id'=>7],
        ['id'=>869,'to_number'=>'971500000869','customer_id'=>null],
    ];
    expect(PreviewWhatsappRecipient::displayForRows($rows))->toEqual([868=>'+974 5••• 0868',867=>'+971 5•••• 0867']);
    DB::table('whatsapp_outbound')->where('id',868)->update(['created_at'=>'2026-11-03 13:45:50']);
    expect(PreviewWhatsappRecipient::displayForRows($rows))->toHaveKey(868); // UTC or venue time, same import.
    DB::table('whatsapp_outbound')->where('id',432)->update(['campaign_id'=>100]);
    expect(PreviewWhatsappRecipient::displayForRows($rows))->toBe([]);
    config(['preview.workspace'=>false]);
    expect(PreviewWhatsappRecipient::displayForRows([['id'=>3,'to_number'=>'sample:974:00000003']]))->toBe([]);
});

it('preserves the source calling code in future masked history and never produces a dialable destination', function(){
    $dials=['974','971','44','1'];
    foreach ([['+974 5000 0123','971','974'],['00971 50 000 0123','974','971'],['5000 0123','974','974'],
        ['971500000023','974','974'],['971500000023',null,'unknown'],['5000 0123',null,'unknown']] as [$to,$country,$expected]) {
        $alias=PreviewWhatsappRecipient::marker(23,$to,$country,$dials);
        expect($alias)->toBe('sample:'.$expected.':00000023')
            ->and(PreviewWhatsappRecipient::marker(23,$alias,'999',$dials))->toBe($alias)
            ->and(WhatsappRecipientNumber::normalize($alias))->toBe('');
    }
    expect(PreviewWhatsappRecipient::displayForRows([['id'=>23,'to_number'=>'sample:974:00000023']]))->toBe([23=>'+974 5••• 0023']);
});

it('uses a linked Qatari contact only for that contacts own unprefixed local number', function(){
    $recipients=[['customerId'=>7,'to'=>'5000-0123'],['customerId'=>7,'to'=>'+971 50 000 0123'],
        ['customerId'=>7,'to'=>'5000 0999'],['customerId'=>8,'to'=>'5000 0123'],['customerId'=>7,'to'=>'+678 12345']];
    $contacts=WhatsappRecipientNumber::contacts($recipients);
    expect(array_map(fn($r)=>WhatsappRecipientNumber::destination($r,$contacts),$recipients))
        ->toBe(['97450000123','971500000123','50000999','50000123','67812345']);
    expect(WhatsappRecipientNumber::normalize('00971 50 000 0123','QA'))->toBe('971500000123');
    foreach (['+974 5••• 0123','sample:974:00000023','5000 0123 ext 3','++97412345678','1234567890123456'] as $value)
        expect(WhatsappRecipientNumber::normalize($value,'QA'))->toBe('');
});

it('anonymizes a future local WhatsApp snapshot without retaining the actual phone or changing audit fields', function () {
    DB::table('whatsapp_outbound')->where('id',1)->update(['to_number'=>null]);
    DB::table('whatsapp_outbound')->where('id',432)->update(['customer_id'=>7,'to_number'=>'5000 0123']);
    DB::table('whatsapp_outbound')->where('id',868)->update(['customer_id'=>7,'to_number'=>'+971 50 000 0123']);
    $seeder = new \Database\Seeders\YopmailEmailSeeder();
    $mask = new \ReflectionMethod($seeder,'maskWhatsappHistory');
    $mask->invoke($seeder);
    $mask->invoke($seeder);
    $rows=DB::table('whatsapp_outbound')->orderBy('id')->get();
    expect($rows->pluck('to_number')->all())->toBe([null,'sample:974:00000432','sample:971:00000868'])
        ->and($rows->pluck('campaign_id')->filter()->map(fn($id)=>(int)$id)->values()->all())->toBe([11,15]);
});
