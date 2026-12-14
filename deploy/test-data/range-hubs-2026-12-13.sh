#!/bin/sh
# Range hub TEST lists (user 2026-12-13: "only test data, so guess"): kioskdmz's 7 locations, towns guessed.
# Usage: run inside the Sun's dmz_php container. Same list for RETAIL and LNS.
for code in RETAIL LNS; do
  php artisan dmz:hub:add $code "DFW Local" "Dallas" --kind=local --msa=TEST --by="test data 2026-12-13"
  php artisan dmz:hub:add $code "Conroe / Houston North" "Conroe" --kind=remote --msa=TEST --by="test data 2026-12-13"
  php artisan dmz:hub:add $code "Austin / Central TX" "Austin" --kind=remote --msa=TEST --by="test data 2026-12-13"
  php artisan dmz:hub:add $code "San Antonio" "San Antonio" --kind=remote --msa=TEST --by="test data 2026-12-13"
  php artisan dmz:hub:add $code "Waco / Central TX" "Waco" --kind=remote --msa=TEST --by="test data 2026-12-13"
  php artisan dmz:hub:add $code "Bryan / College Station" "College Station" --kind=remote --msa=TEST --by="test data 2026-12-13"
  php artisan dmz:hub:add $code "El Paso" "El Paso" --kind=remote --msa=TEST --by="test data 2026-12-13"
done
