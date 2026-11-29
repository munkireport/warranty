Warranty module
==============

Provides warranty status information that is uploaded via a csv file through the admin page.

Starting with Apple's new random serial numbers introduced with the 14"/16" 2021 Macbook Pro, it is not possible for MunkiReport to estimate when a Mac was manufactured.

This module can also get the machine's warranty using the on device warranty information that is present on macOS Big Sur or higher. If your org blocks iCloud sign in, this module will not automatically update warranty information because of Apple's requirement of having an active iCloud account.

On macOS 27 and later, Apple may store on-device coverage in `~/Library/Application Support/com.apple.NewDeviceOutreach/caches/coverageDetails/{serial}.json` instead of `*_Warranty.plist`. The client script uses the older plist when it exists, otherwise the JSON file that matches this Mac's serial.

csv file format
---

```
"serial_number","purchase_date","end_date"
"3X6RHPJ3P7QM","2016-06-09","2020-06-09"
"CLJW1VCQMD6N","2020-04-14","2024-04-14"
"8WSF8O4BHDNK","2019-10-18","2023-10-18"
```

Remarks
---

* The admin needs to update the warranty status via the admin page
* Only machines that are already in MunkiReport can be uploaded 

Table Schema
---
* purchase_date (string) Date in the following format: yyyy-mm-dd
* end_date (string) Date in the following format: yyyy-mm-dd
* status (string) One of the following strings: 
  * Supported
  * Expired
  * Limited Warranty
  * Unknown
  * AppleCare
* est_mfg_date (string) Date in the following format: yyyy-mm-dd
* icloud_logged_in (boolean) If the Mac has a user that is signed into iCloud, required for automated warranty lookups new in Big Sur
* age_years (integer) Derived full years old based on the best available date source
* age_bucket (string) Derived bucket used by the Hardware Age widget and listing filter (`0`, `1`, `2`, ..., `Unknown`)
* age_source (string) Source used to derive age (`applecare_start_date`, `est_mfg_date`, `purchase_date`, `none`)
* age_reference_date (string) Date used to derive age in yyyy-mm-dd format

Age Source Priority
---
Hardware age is derived using this source order:

1. Earliest AppleCare `startDateTime` (if AppleCare module/table data is present)
2. `est_mfg_date`
3. `purchase_date`
4. `Unknown` when no usable date is available

AppleCare Authority (Option A)
---
When AppleCare data is available for a device, warranty fields defer to AppleCare:

1. `est_mfg_date` uses earliest AppleCare `startDateTime` minus 7 days
2. `purchase_date` uses earliest AppleCare `startDateTime`
3. Current warranty `status` and `end_date` use the current AppleCare coverage row (active plan first, then primary/latest fallback)

This applies during client check-in processing and from Warranty admin "Rebuild Warranty Fields (AppleCare Wins)".

