/**
 * venueCategories.js — the venue taxonomy shared across the admin dashboard, the
 * customer storefront and the create-event flow.
 *
 * A venue/listing has a MAIN category (`listings.category`) and a TYPE / subcategory
 * (kept in the existing `listings.sport_category` column, so non-sports types like
 * "Bowling" or "Podcast Studio" live there too). Default category is 'sports' so
 * everything keeps working before the category migration is applied.
 */

export const VENUE_CATEGORIES = [
  {
    key: 'sports',
    label: 'Sports',
    blurb: 'Courts, pitches, gyms & clubs',
    subcategories: ['Football', 'Padel', 'Tennis', 'Basketball', 'Cricket', 'Volleyball', 'Badminton', 'Squash', 'Swimming', 'Gym', 'Other'],
  },
  {
    key: 'hangout',
    label: 'Hangout',
    blurb: 'Restaurants, bowling, escape rooms & more',
    subcategories: ['Restaurant', 'Café', 'Escape Room', 'Bowling', 'Billiards', 'Pool', 'Snooker', 'Darts', 'Shuffleboard', 'Mini Golf', 'Arcade', 'VR Gaming', 'AR Gaming', 'Laser Maze', 'Racing Simulator', 'Flight Simulator', 'Golf Simulator', 'Laser Tag', 'Archery Tag', 'Axe Throwing', 'Knife Throwing', 'Karaoke', 'Cinema', 'Desert Safari', 'Party Hall', 'Other'],
  },
  {
    key: 'work',
    label: 'Work',
    blurb: 'Studios & creative / work spaces',
    subcategories: ['Podcast Studio', 'Content / Creator Room', 'Photo Studio', 'Meeting Room', 'Coworking Desk', 'Event Space', 'Other'],
  },
]

export const CATEGORY_BY_KEY = Object.fromEntries(VENUE_CATEGORIES.map(c => [c.key, c]))

// Normalise any stored value to a known category key (missing/legacy → 'sports').
export function normCategory(key) {
  const k = String(key || '').toLowerCase()
  return CATEGORY_BY_KEY[k] ? k : 'sports'
}
export function categoryLabel(key) { return CATEGORY_BY_KEY[normCategory(key)].label }
export function subcategoriesFor(key) { return CATEGORY_BY_KEY[normCategory(key)].subcategories }

export const SPORTS = [
  'Football','Futsal','American Football','Australian Rules Football','Rugby Union','Rugby League','Touch Rugby','Gaelic Football',
  'Basketball','3x3 Basketball','Netball','Handball','Volleyball','Beach Volleyball','Water Polo','Dodgeball','Korfball',
  'Tennis','Padel','Pickleball','Squash','Racquetball','Badminton','Table Tennis','Platform Tennis','Real Tennis',
  'Cricket','Baseball','Softball','Kickball','Lacrosse','Field Hockey','Ice Hockey','Roller Hockey','Floorball','Polo','Bandy','Hurling','Shinty',
  'Swimming','Diving','Synchronized Swimming','Open Water Swimming','Aquafitness','Kayaking','Canoeing','Rowing','Dragon Boat','Stand-up Paddle','Surfing','Bodyboarding','Windsurfing','Kitesurfing','Wakeboarding','Water Skiing','Sailing','Yachting','Scuba Diving','Freediving','Snorkeling','Jet Ski','Flyboard',
  'Running','Track & Field','Cross Country','Marathon','Trail Running','Triathlon','Duathlon','Aquathlon','Orienteering','Race Walking',
  'Cycling','Road Cycling','Mountain Biking','BMX','Track Cycling','Gravel Cycling','Cyclocross','Indoor Cycling','Spinning',
  'Golf','Disc Golf','Footgolf',
  'Tenpin Bowling','Lawn Bowls','Bocce','Petanque','Curling',
  'Skateboarding','Rollerblading','Roller Derby','Scootering','Parkour','Bouldering','Rock Climbing','Indoor Climbing','Ice Climbing','Canyoning','Abseiling',
  'Yoga','Pilates','Barre','Aerial Yoga','Aerial Silks','Meditation','Tai Chi','Qigong',
  'Dance','Ballet','Ballroom','Zumba','Hip Hop','Contemporary','Jazz Dance','Salsa','Bachata','Tango','Flamenco','Break Dance','Pole Dance',
  'Boxing','Kickboxing','Muay Thai','Karate','Taekwondo','Judo','Jiu-Jitsu','Brazilian Jiu-Jitsu','Wrestling','Sumo','MMA','Krav Maga','Aikido','Kung Fu','Wushu','Capoeira','Fencing','Kendo','Arnis',
  'Weightlifting','Powerlifting','CrossFit','Bodybuilding','Calisthenics','Functional Training','HIIT','Circuit Training','Strongman','Olympic Lifting',
  'Gymnastics','Rhythmic Gymnastics','Trampoline','Acrobatics','Cheerleading','Parkour & Freerunning',
  'Equestrian','Showjumping','Dressage','Polo (Equestrian)','Horse Racing','Endurance Riding',
  'Archery','Shooting','Clay Pigeon','Paintball','Airsoft',
  'Skiing','Alpine Skiing','Cross-Country Skiing','Ski Jumping','Snowboarding','Snowshoeing','Sledding','Luge','Bobsled','Ice Skating','Figure Skating','Speed Skating',
  'Chess','Checkers','Esports','Console Gaming','PC Gaming','Poker',
  'Falconry','Camel Racing','Camel Riding','Horse Riding','Pony Riding','Dune Bashing','Sandboarding','Sand Skiing','Overnight Desert Camp','Dune Buggy','Buggy Tour','Quad Biking','ATV Riding','UTV Riding','Karting','Go-Karting','Motorsport','Motocross','Enduro','Supercross','Rally Driving','Drift Racing','Drifting','Dirt Biking','Hill Climbing','4x4 Off-Roading','Off-Road Driving','Desert Driving Experience','Dune Bashing Tour',
  'Hot Air Ballooning','Skydiving','Indoor Skydiving','Paragliding','Hang Gliding','Parasailing','Bungee Jumping','Zip Lining','Ziplining Adventure','Base Jumping','Wingsuit Flying','Glider Flying','Sailplane','Ultralight Flying','Helicopter Tour','Seaplane Tour','Drone Racing',
  'Caving','Spelunking','Hiking','Trekking','Backpacking','Mountaineering','Via Ferrata','Rappelling','Bouldering Outdoor',
  'Fishing','Sport Fishing','Deep Sea Fishing','Fly Fishing','Spearfishing','Crabbing',
  'Flyboarding','Hoverboarding','eFoiling','Hydrofoiling','Banana Boat','Tubing','White Water Rafting','Canyoneering','Coasteering',
  'Trampoline Park','Inflatable Park','Aqua Park','Ninja Warrior Course','Obstacle Course Racing','Spartan Race',
  'Bubble Football','Foot Volley','Sepak Takraw','Kabaddi','Kho Kho','Ultimate Frisbee','Frisbee Golf',
  'Ice Fishing','Snowmobiling','Ice Climbing Tour','Glacier Walking','Igloo Building',
  'Dog Sledding','Reindeer Sledding','Camel Polo','Horse Polo','Beach Polo','Beach Soccer','Beach Tennis','Beach Wrestling','Beach Handball',
  'Aerobics','Step Aerobics','Jumping Fitness','Rebounder','Rowing Machine Classes','Boxercise','Boot Camp','Military Fitness',
  'Cricket Simulator',
].sort((a, b) => a.localeCompare(b))
