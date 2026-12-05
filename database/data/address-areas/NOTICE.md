# Address list (District → Area): where it came from

- **`bd_addresses.json`** is the address list, exactly as the Project Owner gave it on 2026-12-05
  (`banij_master_addresses_delivery_zones.json`, the master list): 64 districts and 5,961 areas. Each
  district has its division and country. Each area has the postcode it suggests, the other postcodes it
  may have, and its delivery zone (`dhaka_inside`, `dhaka_sub` or `dhaka_outside`). The names are the
  Project Owner's spellings, and they are what everyone sees.
- **`banij.json`** is what Banij keeps about the same places, and nothing else:
    - each district's `bd_locations` id (`district`), the name shown, the zone its areas follow unless they
      have their own, and other spellings;
    - for the areas that need it:
        - the id the area already had (`code`);
        - the old spellings it is still found by (`was`, `also_was`);
        - `zone_was`, the zone Banij gave it before the list had zones;
        - the upazila an area stands for, where its name does not say (`upazila`);
    - places Banij had that the list no longer names (`listed: false`), either merged into the place they are
      (`blend_into`) or switched off (`retire`). A merged place points at the one kept, and its old id still
      reaches it.
- `address-areas:import` (and the migrations `2026_12_17_100000_add_postcodes_to_address_areas` and `2026_12_18_100000_make_the_address_list_exact`) adds what is
  missing and fills postcodes and divisions not yet known. It never changes what staff set, with three
  exceptions:
    - a name still spelt the old way is put right, once;
    - every name in the list is an area of its own, except a wrong spelling of a place it also has (`blend_into`,
      Bogra Sadar for Bogura Sadar), which is merged into the right one and still finds it; a spelling another area was also found by goes to the
      area of that name, and the older list's audit notes (another district, a lookalike) are cleared;
    - an area still in its `zone_was` zone moves to the list's zone. A zone staff chose stays.
- No area id (`area:{district}:{code}`) ever changes or goes, so every address and order saved before still
  names the same area.
- **Zones**: the list's. Dhaka district follows Inside Dhaka and every other district Outside Dhaka. An
  area keeps a zone of its own only where the list puts it elsewhere:
    - Sub-Dhaka: 132 areas of Dhaka (Savar, Ashulia, Keraniganj, Tongi and more), 31 of Narayanganj and 39
      of Gazipur;
    - Outside Dhaka: Oxygen, in Dhaka.

    Staff change zones in Delivery settings.

- People choose only District → Area and type the street. Division, postcode, country and country code are
  filled in from the area (`App\Domain\Location\Queries\AreaAddress`). A postcode the person corrected (four
  digits) is kept.
