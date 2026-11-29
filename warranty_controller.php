<?php

/**
 * Warranty module class
 *
 * @package munkireport
 * @author AvB
 **/
class Warranty_controller extends Module_controller
{
    public function __construct()
    {
        // Store module path
        $this->module_path = dirname(__FILE__);
    }

    public function admin()
    {
        if (! $this->authorized('global')) {
            die('You need to be admin');
        }

        require $this->module_path . '/warranty_upload.php';
        $uploader = new Warranty_upload;
        $obj = new View();
        $obj->view('admin_form', ['result' => $uploader->handleUpload()], $this->module_path . '/views/');
    }

    public function update_status()
    {
        if (! $this->authorized('global')) {
            jsonView(['error' => 'Not authorized'], 403);
            return;
        }
        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonView(['error' => 'POST required'], 405);
            return;
        }

        jsonView(
            [
                'updated' => Warranty_model::where('end_date', '<', date('Y-m-d'))
                    ->where('warranty.status', '!=', 'Expired')
                    ->filter()
                    ->update(['warranty.status' => 'Expired'])
            ]
        );
    }

    /**
     * Return age source usage counts for admin visibility.
     *
     * @return void
     */
    public function age_source_stats()
    {
        $conn = Warranty_model::getConnectionResolver()->connection();
        $schema = $conn->getSchemaBuilder();
        $hasAgeFields = $schema->hasColumn('warranty', 'age_source')
            && $schema->hasColumn('warranty', 'age_bucket');

        if (! $hasAgeFields) {
            jsonView([
                'available' => false,
                'message' => 'Age fields are not available yet. Run migrations first.',
            ]);
            return;
        }

        $rows = Warranty_model::selectRaw('warranty.age_source as age_source, count(*) as count')
            ->filter()
            ->groupBy('warranty.age_source')
            ->orderBy('count', 'desc')
            ->get()
            ->toArray();

        $unknownCount = Warranty_model::where('warranty.age_bucket', 'Unknown')
            ->filter()
            ->count();

        jsonView([
            'available' => true,
            'rows' => $rows,
            'unknown_count' => $unknownCount,
        ]);
    }

    /**
     * Return a sanity report for contradictory warranty rows without AppleCare data.
     *
     * @return void
     */
    public function data_sanity_stats()
    {
        $rows = Warranty_model::selectRaw('warranty.serial_number as serial_number, warranty.purchase_date as purchase_date, warranty.est_mfg_date as est_mfg_date, warranty.end_date as end_date, warranty.status as status, machine.computer_name as computer_name')
            ->leftJoin('machine', 'machine.serial_number', '=', 'warranty.serial_number')
            ->filter()
            ->get()
            ->toArray();

        $serials = array_values(array_unique(array_filter(array_column($rows, 'serial_number'))));
        $applecareSerials = [];
        $conn = Warranty_model::getConnectionResolver()->connection();
        $schema = $conn->getSchemaBuilder();
        if (!empty($serials) && $schema->hasTable('applecare')) {
            $applecareSerials = $conn->table('applecare')
                ->whereIn('serial_number', $serials)
                ->whereNotNull('serial_number')
                ->distinct()
                ->pluck('serial_number')
                ->toArray();
        }
        $applecareSerialSet = array_flip($applecareSerials);

        $mismatches = [];
        $ruleCounts = [];
        $todayTs = strtotime(date('Y-m-d'));
        foreach ($rows as $row) {
            $serial = $row['serial_number'] ?? '';
            if (!$serial || isset($applecareSerialSet[$serial])) {
                continue;
            }

            $mfgDate = $row['est_mfg_date'] ?? null;
            $purchaseDate = $row['purchase_date'] ?? null;
            $endDate = $row['end_date'] ?? null;
            $status = strtoupper(trim((string) ($row['status'] ?? '')));

            $mfgTs = (!empty($mfgDate) && $mfgDate !== 'Unknown') ? strtotime($mfgDate) : false;
            $purchaseTs = (!empty($purchaseDate) && $purchaseDate !== 'Unknown') ? strtotime($purchaseDate) : false;
            $endTs = (!empty($endDate) && $endDate !== 'Unknown') ? strtotime($endDate) : false;

            $reasons = [];
            if (!empty($mfgDate) && $mfgDate !== 'Unknown' && $mfgTs === false) {
                $reasons[] = 'invalid_est_mfg_date';
            }
            if (!empty($purchaseDate) && $purchaseDate !== 'Unknown' && $purchaseTs === false) {
                $reasons[] = 'invalid_purchase_date';
            }
            if (!empty($endDate) && $endDate !== 'Unknown' && $endTs === false) {
                $reasons[] = 'invalid_end_date';
            }

            if ($mfgTs !== false && $endTs !== false && $endTs < $mfgTs) {
                $reasons[] = 'end_before_est_mfg';
            }
            if ($mfgTs !== false && $purchaseTs !== false && $purchaseTs < $mfgTs) {
                $reasons[] = 'purchase_before_est_mfg';
            }
            if ($purchaseTs !== false && $endTs !== false && $purchaseTs > $endTs) {
                $reasons[] = 'purchase_after_end';
            }

            $supportedStatuses = ['SUPPORTED', 'APPLECARE', 'LIMITED WARRANTY'];
            if (in_array($status, $supportedStatuses, true) && $endTs !== false && $endTs < $todayTs) {
                $reasons[] = 'status_supported_but_end_in_past';
            }
            if ($status === 'EXPIRED' && $endTs !== false && $endTs >= $todayTs) {
                $reasons[] = 'status_expired_but_end_in_future';
            }

            if (empty($reasons)) {
                continue;
            }

            foreach ($reasons as $reason) {
                $ruleCounts[$reason] = ($ruleCounts[$reason] ?? 0) + 1;
                $yearsGap = null;
                if ($mfgTs !== false && $endTs !== false) {
                    $yearsGap = round(($mfgTs - $endTs) / (365.25 * 24 * 60 * 60), 1);
                }
                $mismatches[] = [
                    'rule' => $reason,
                    'serial_number' => $serial,
                    'computer_name' => $row['computer_name'] ?? '',
                    'status' => $row['status'] ?? '',
                    'est_mfg_date' => $mfgDate,
                    'purchase_date' => $purchaseDate,
                    'end_date' => $endDate,
                    'years_gap' => $yearsGap,
                ];
            }
        }

        usort($mismatches, function ($a, $b) {
            return ($b['years_gap'] <=> $a['years_gap']);
        });

        jsonView([
            'scanned' => count($rows),
            'mismatch_count' => count($mismatches),
            'rule_counts' => $ruleCounts,
            'sample' => array_slice($mismatches, 0, 25),
        ]);
    }

    /**
     * Fix no-AppleCare mismatches by clearing stale warranty dates and setting status Unknown.
     *
     * @return void
     */
    public function fix_no_applecare_mismatches()
    {
        if (! $this->authorized('global')) {
            jsonView(['success' => false, 'message' => 'Not authorized'], 403);
            return;
        }
        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonView(['success' => false, 'message' => 'POST required'], 405);
            return;
        }

        $rows = Warranty_model::selectRaw('warranty.id as id, warranty.serial_number as serial_number, warranty.purchase_date as purchase_date, warranty.est_mfg_date as est_mfg_date, warranty.end_date as end_date, warranty.status as status')
            ->filter()
            ->get()
            ->toArray();

        $serials = array_values(array_unique(array_filter(array_column($rows, 'serial_number'))));
        $applecareSerials = [];
        $conn = Warranty_model::getConnectionResolver()->connection();
        $schema = $conn->getSchemaBuilder();
        if (!empty($serials) && $schema->hasTable('applecare')) {
            $applecareSerials = $conn->table('applecare')
                ->whereIn('serial_number', $serials)
                ->whereNotNull('serial_number')
                ->distinct()
                ->pluck('serial_number')
                ->toArray();
        }
        $applecareSerialSet = array_flip($applecareSerials);

        $todayTs = strtotime(date('Y-m-d'));
        $updated = 0;
        $matched = 0;

        foreach ($rows as $row) {
            $serial = $row['serial_number'] ?? '';
            if (!$serial || isset($applecareSerialSet[$serial])) {
                continue;
            }

            $mfgDate = $row['est_mfg_date'] ?? null;
            $purchaseDate = $row['purchase_date'] ?? null;
            $endDate = $row['end_date'] ?? null;
            $status = strtoupper(trim((string) ($row['status'] ?? '')));

            $mfgTs = (!empty($mfgDate) && $mfgDate !== 'Unknown') ? strtotime($mfgDate) : false;
            $purchaseTs = (!empty($purchaseDate) && $purchaseDate !== 'Unknown') ? strtotime($purchaseDate) : false;
            $endTs = (!empty($endDate) && $endDate !== 'Unknown') ? strtotime($endDate) : false;

            $hasMismatch = false;
            if (!empty($mfgDate) && $mfgDate !== 'Unknown' && $mfgTs === false) {
                $hasMismatch = true;
            }
            if (!empty($purchaseDate) && $purchaseDate !== 'Unknown' && $purchaseTs === false) {
                $hasMismatch = true;
            }
            if (!empty($endDate) && $endDate !== 'Unknown' && $endTs === false) {
                $hasMismatch = true;
            }
            if ($mfgTs !== false && $endTs !== false && $endTs < $mfgTs) {
                $hasMismatch = true;
            }
            if ($mfgTs !== false && $purchaseTs !== false && $purchaseTs < $mfgTs) {
                $hasMismatch = true;
            }
            if ($purchaseTs !== false && $endTs !== false && $purchaseTs > $endTs) {
                $hasMismatch = true;
            }

            $supportedStatuses = ['SUPPORTED', 'APPLECARE', 'LIMITED WARRANTY'];
            if (in_array($status, $supportedStatuses, true) && $endTs !== false && $endTs < $todayTs) {
                $hasMismatch = true;
            }
            if ($status === 'EXPIRED' && $endTs !== false && $endTs >= $todayTs) {
                $hasMismatch = true;
            }

            if (!$hasMismatch) {
                continue;
            }

            $matched++;
            $changes = [];
            if (($row['purchase_date'] ?? null) !== null) {
                $changes['purchase_date'] = null;
            }
            if (($row['end_date'] ?? null) !== null) {
                $changes['end_date'] = null;
            }
            if (($row['status'] ?? null) !== 'Unknown') {
                $changes['status'] = 'Unknown';
            }

            if (!empty($changes)) {
                Warranty_model::where('id', $row['id'])->update($changes);
                $updated++;
            }
        }

        jsonView([
            'success' => true,
            'scanned' => count($rows),
            'matched' => $matched,
            'updated' => $updated,
        ]);
    }

    /**
     * Rebuild derived warranty fields for current scope.
     *
     * AppleCare wins when available:
     * - est_mfg_date from earliest AppleCare startDateTime
     * - status/end_date from the current AppleCare coverage row
     * - age_* derived from AppleCare startDateTime fallback chain
     *
     * @return void
     */
    public function rebuild_age_fields()
    {
        if (! $this->authorized('global')) {
            jsonView(['success' => false, 'message' => 'Not authorized'], 403);
            return;
        }
        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonView(['success' => false, 'message' => 'POST required'], 405);
            return;
        }

        $conn = Warranty_model::getConnectionResolver()->connection();
        $schema = $conn->getSchemaBuilder();
        $hasAgeFields = $schema->hasColumn('warranty', 'age_years')
            && $schema->hasColumn('warranty', 'age_bucket')
            && $schema->hasColumn('warranty', 'age_source')
            && $schema->hasColumn('warranty', 'age_reference_date');

        $select = 'warranty.id as id, warranty.serial_number as serial_number, warranty.status as status, warranty.end_date as end_date, warranty.est_mfg_date as est_mfg_date, warranty.purchase_date as purchase_date';
        if ($hasAgeFields) {
            $select .= ', warranty.age_years as age_years, warranty.age_bucket as age_bucket, warranty.age_source as age_source, warranty.age_reference_date as age_reference_date';
        }

        $items = Warranty_model::selectRaw($select)
            ->filter()
            ->get()
            ->toArray();

        $serials = array_values(array_unique(array_filter(array_column($items, 'serial_number'))));
        $applecareStartDates = $this->getApplecareStartDateMap($serials);
        $applecareStatusData = $this->getApplecareCurrentCoverageMap($serials);
        $now = date_create();
        $updated = 0;

        foreach ($items as $item) {
            $computed = $this->resolveWarrantyAgeData($item, $applecareStartDates, $now);
            $updateData = [];
            $serialNumber = $item['serial_number'] ?? '';

            if ($serialNumber && !empty($applecareStartDates[$serialNumber])) {
                $applecareStartDate = date('Y-m-d', strtotime($applecareStartDates[$serialNumber]));
                $applecareEstimatedMfgDate = date('Y-m-d', strtotime($applecareStartDate . ' - 7 days'));
                if (($item['est_mfg_date'] ?? null) !== $applecareEstimatedMfgDate) {
                    $updateData['est_mfg_date'] = $applecareEstimatedMfgDate;
                }
                if (($item['purchase_date'] ?? null) !== $applecareStartDate) {
                    $updateData['purchase_date'] = $applecareStartDate;
                }
            }

            if ($serialNumber && !empty($applecareStatusData[$serialNumber])) {
                $statusData = $applecareStatusData[$serialNumber];
                if (($item['status'] ?? null) !== $statusData['status']) {
                    $updateData['status'] = $statusData['status'];
                }
                if (($item['end_date'] ?? null) !== $statusData['end_date']) {
                    $updateData['end_date'] = $statusData['end_date'];
                }
            }

            if ($hasAgeFields) {
                if ((isset($item['age_years']) ? (string) $item['age_years'] : null) !== (isset($computed['age_years']) ? (string) $computed['age_years'] : null)) {
                    $updateData['age_years'] = $computed['age_years'];
                }
                if (($item['age_bucket'] ?? null) !== $computed['age_bucket']) {
                    $updateData['age_bucket'] = $computed['age_bucket'];
                }
                if (($item['age_source'] ?? null) !== $computed['age_source']) {
                    $updateData['age_source'] = $computed['age_source'];
                }
                if (($item['age_reference_date'] ?? null) !== $computed['age_reference_date']) {
                    $updateData['age_reference_date'] = $computed['age_reference_date'];
                }
            }

            if (!empty($updateData)) {
                Warranty_model::where('id', $item['id'])->update($updateData);
                $updated++;
            }
        }

        jsonView([
            'success' => true,
            'scanned' => count($items),
            'updated' => $updated,
            'age_fields_present' => $hasAgeFields,
        ]);
    }

    public function report($serial_number = '')
    {
        jsonView(
            Warranty_model::where('warranty.serial_number', $serial_number)
                ->filter()
                ->first()
                ->toArray()
        );
    }

    /**
     * Get estimate_manufactured_date
     * See http://www.macrumors.com/2010/04/16/apple-tweaks-serial-number-format-with-new-macbook-pro/ for details about serial numbers
     * 
     * This function does not work with Apple's new random serial numbers starting with the 2021 14"/16" MacBook Pro
     *
     * @return void
     * @author AvB
     **/
    public function estimate_manufactured_date($serial_number = '')
    {
        // Remove non-serial number characters
        $serial_number = preg_replace("/[^A-Za-z0-9_\-]/", '', $serial_number);

        // Get machine model
        $machine_model = Machine_model::select('machine.machine_model')->where('machine.serial_number', $serial_number)
                            ->first()
                            ->toArray()["machine_model"];

        $mfg_date = 'Unknown';

        // We only want to run this function on pre-random serial number Macs
        if ((strpos($machine_model, "iMac") !== false || strpos($machine_model, "MacBook") !== false || strpos($machine_model, "Macmini") !== false || strpos($machine_model, "MacPro") !== false || strpos($machine_model, "Xserve") !== false) && ! strpos($machine_model, "MacBookPro18") !== false){

            if (strlen($serial_number) == 11) {
                $year = $serial_number[2];
                $est_year = 2000 + strpos('   3456789012', $year);
                $week = max(1, intval(substr($serial_number, 3, 2)));
                $strtime = sprintf('%sW%02s1', $est_year, $week);
                $mfg_date = date('Y-m-d', strtotime($strtime));
            } else if (strlen($serial_number) == 12) {

                // These arrary should never change
                $macs_2020 = array("MacBookAir9,1", "MacBookAir10,1", "MacBookPro16,3", "MacBookPro16,2", "MacBookPro17,1", "MacBookPro18,1", "MacBookPro18,2", "MacBookPro18,3", "MacBookPro18,4", "iMac20,1", "iMac20,2", "iMac21,1", "iMac21,2", "Macmini9,1");
                $macs_2010_2020 = array("MacBookAir8,2", "MacBookPro16,1", "MacBookPro16,4", "MacBookPro15,4", "MacBookPro15,2", "MacBookPro18,2", "MacBookPro18,3", "iMacPro1,1", "iMac18,1", "iMac19,1", "iMac19,2", "Macmini8,1", "MacPro7,1");

                $year_code = 'cdfghjklmnpqrstvwxyz';
                $year = strtolower($serial_number[3]);
                $est_year = intval(strpos($year_code, $year) / 2);

                // Set Mac decade
                if (in_array($machine_model, $macs_2020)){
                    $decade = 2020;
                } else if (in_array($machine_model, $macs_2010_2020)){
                    // For Macs made in 2010's and 2020's, check the year date for decade comparison
                    if ($est_year < 6){
                        $decade = 2020;
                    } else {
                        $decade = 2010;
                    }
                } else {
                    $decade = 2010;
                }

                $est_year = $decade + $est_year;
                $est_half = strpos($year_code, $year) % 2;
                $week_code = ' 123456789cdfghjklmnpqrtvwxy';
                $week = strtolower(substr($serial_number, 4, 1));
                $est_week = strpos($week_code, $week) + ($est_half * 26);            
                $strtime = sprintf('%sW%02s1', $est_year, $est_week);
                $mfg_date = date('Y-m-d', strtotime($strtime));
            }
        }

        jsonView(['date' => $mfg_date]);
    }
    
    /**
     * Get Warranty statistics
     *
     * @param bool $alert Filter on 30 days
     **/
    public function get_stats($alert = false)
    {
        if ($alert) {
            $between = [date('Y-m-d'), date('Y-m-d', strtotime('+30days'))];
        } else {
            $between = [date('Y-m-d', strtotime('-20years')), date('Y-m-d', strtotime('+20 years'))];
        }

        jsonView(
            Warranty_model::selectRaw('count(*) as count, warranty.status')
                ->whereBetween('end_date', $between)
                ->filter()
                ->groupBy('warranty.status')
                ->orderBy('count', 'desc')
                ->get()
        );
    }

    /**
     * Get Warranty statistics
     *
     * @param bool $alert Filter on 30 days
     **/
    public function get_machines_expiring_next_month()
    {
        $between = [date('Y-m-d'), date('Y-m-d', strtotime('+30days'))];

        jsonView(
            Warranty_model::selectRaw('machine.computer_name, warranty.status')
                ->whereBetween('end_date', $between)
                ->join('machine', 'machine.serial_number', '=', 'warranty.serial_number')    
                ->filter()
                ->orderBy('end_date', 'desc')
                ->get()
                ->toArray()
        );
    }

    /**
     * Generate age data for age widget, using est_mfg_date and purchase date
     *
     * @author AvB
     **/
    public function age()
    {
        $ages = [];
        $out = [];
        $pendingUpdates = [];
        $conn = Warranty_model::getConnectionResolver()->connection();
        $schema = $conn->getSchemaBuilder();
        $hasAgeFields = $schema->hasColumn('warranty', 'age_years')
            && $schema->hasColumn('warranty', 'age_bucket')
            && $schema->hasColumn('warranty', 'age_source')
            && $schema->hasColumn('warranty', 'age_reference_date');

        $select = 'warranty.id as id, warranty.serial_number as serial_number, warranty.est_mfg_date as est_mfg_date, warranty.purchase_date as purchase_date';
        if ($hasAgeFields) {
            $select .= ', warranty.age_years as age_years, warranty.age_bucket as age_bucket, warranty.age_source as age_source, warranty.age_reference_date as age_reference_date';
        }

        $items = Warranty_model::selectRaw($select)
            ->filter()
            ->get()
            ->toArray();

        $serials = array_values(array_unique(array_filter(array_column($items, 'serial_number'))));
        $applecareStartDates = $this->getApplecareStartDateMap($serials);

        $now = date_create();
        foreach ($items as $item) {
            $computed = $this->resolveWarrantyAgeData($item, $applecareStartDates, $now);
            $bucket = $computed['age_bucket'];

            $ages[$bucket] = $ages[$bucket] ?? 0;
            $ages[$bucket]++;

            if ($hasAgeFields && (
                (isset($item['age_years']) ? (string) $item['age_years'] : null) !== (isset($computed['age_years']) ? (string) $computed['age_years'] : null) ||
                ($item['age_bucket'] ?? null) !== $computed['age_bucket'] ||
                ($item['age_source'] ?? null) !== $computed['age_source'] ||
                ($item['age_reference_date'] ?? null) !== $computed['age_reference_date']
            )) {
                $pendingUpdates[$item['id']] = [
                    'age_years' => $computed['age_years'],
                    'age_bucket' => $computed['age_bucket'],
                    'age_source' => $computed['age_source'],
                    'age_reference_date' => $computed['age_reference_date'],
                ];
            }
        }

        // Persist derived age data so listing filters match widget buckets exactly.
        if ($hasAgeFields) {
            foreach ($pendingUpdates as $id => $updateData) {
                Warranty_model::where('id', $id)->update($updateData);
            }
        }

        $unknownCount = $ages['Unknown'] ?? 0;
        unset($ages['Unknown']);
        ksort($ages, SORT_NUMERIC);

        foreach ($ages as $label => $value) {
            if ((int) $label === 0) {
                $label = '<1';
            }
            $out[] = ['label' => (string) $label, 'count' => $value];
        }

        if ($unknownCount > 0) {
            $out[] = ['label' => 'Unknown', 'count' => $unknownCount];
        }

        jsonView($out);
    }

    /**
     * Return a map of serial_number => earliest AppleCare coverage start date.
     *
     * @param array $serials
     * @return array
     */
    private function getApplecareStartDateMap(array $serials)
    {
        $startDates = [];
        if (empty($serials)) {
            return $startDates;
        }

        $conn = Warranty_model::getConnectionResolver()->connection();
        $schema = $conn->getSchemaBuilder();
        if (! $schema->hasTable('applecare') || ! $schema->hasColumn('applecare', 'startDateTime')) {
            return $startDates;
        }

        $applecareQuery = $conn->table('applecare')
            ->select('serial_number')
            ->selectRaw('MIN(startDateTime) as start_date')
            ->whereIn('serial_number', $serials)
            ->whereNotNull('startDateTime');

        foreach ($applecareQuery->groupBy('serial_number')->get() as $row) {
            $startDates[$row->serial_number] = $row->start_date;
        }

        return $startDates;
    }

    /**
     * Return a map of serial_number => warranty status/end_date from AppleCare.
     * Uses an active AppleCare plan when present, otherwise falls back to primary/latest.
     *
     * @param array $serials
     * @return array
     */
    private function getApplecareCurrentCoverageMap(array $serials)
    {
        $coverageMap = [];
        if (empty($serials)) {
            return $coverageMap;
        }

        $conn = Warranty_model::getConnectionResolver()->connection();
        $schema = $conn->getSchemaBuilder();
        if (! $schema->hasTable('applecare')
            || ! $schema->hasColumn('applecare', 'status')
            || ! $schema->hasColumn('applecare', 'isCanceled')
            || ! $schema->hasColumn('applecare', 'endDateTime')) {
            return $coverageMap;
        }

        $selectColumns = ['serial_number', 'status', 'isCanceled', 'endDateTime', 'paymentType', 'description'];
        if ($schema->hasColumn('applecare', 'is_primary')) {
            $selectColumns[] = 'is_primary';
        }

        $rowsBySerial = [];
        foreach ($conn->table('applecare')->select($selectColumns)->whereIn('serial_number', $serials)->get() as $row) {
            if (empty($row->serial_number)) {
                continue;
            }
            $rowsBySerial[$row->serial_number][] = (array) $row;
        }

        $today = date('Y-m-d');
        foreach ($rowsBySerial as $serial => $rows) {
            $activeRows = [];
            $primaryRow = null;
            $latestRow = null;
            $latestEndDate = null;

            foreach ($rows as $row) {
                $status = strtoupper($row['status'] ?? '');
                $isCanceled = !empty($row['isCanceled']);
                $endDate = !empty($row['endDateTime']) ? date('Y-m-d', strtotime($row['endDateTime'])) : null;

                if ($status === 'ACTIVE' && ! $isCanceled && $endDate && $endDate >= $today) {
                    $activeRows[] = $row;
                }
                if (isset($row['is_primary']) && (int) $row['is_primary'] === 1) {
                    $primaryRow = $row;
                }
                if ($endDate && ($latestEndDate === null || $endDate > $latestEndDate)) {
                    $latestEndDate = $endDate;
                    $latestRow = $row;
                } elseif ($latestRow === null) {
                    $latestRow = $row;
                }
            }

            if (!empty($activeRows)) {
                usort($activeRows, function ($a, $b) {
                    $aEnd = !empty($a['endDateTime']) ? date('Y-m-d', strtotime($a['endDateTime'])) : '1970-01-01';
                    $bEnd = !empty($b['endDateTime']) ? date('Y-m-d', strtotime($b['endDateTime'])) : '1970-01-01';
                    return strcmp($bEnd, $aEnd);
                });
                $selectedRow = $activeRows[0];
            } elseif ($primaryRow) {
                $selectedRow = $primaryRow;
            } else {
                $selectedRow = $latestRow;
            }

            if ($selectedRow) {
                $coverageMap[$serial] = $this->mapApplecareRowToWarrantyFields($selectedRow);
            }
        }

        return $coverageMap;
    }

    /**
     * Convert an AppleCare row to warranty status/end_date values.
     *
     * @param array $row
     * @return array
     */
    private function mapApplecareRowToWarrantyFields(array $row)
    {
        $today = date('Y-m-d');
        $status = strtoupper($row['status'] ?? '');
        $isCanceled = !empty($row['isCanceled']);
        $endDate = !empty($row['endDateTime']) ? date('Y-m-d', strtotime($row['endDateTime'])) : null;
        $paymentType = strtoupper((string) ($row['paymentType'] ?? ''));
        $description = strtoupper((string) ($row['description'] ?? ''));

        $isActive = $status === 'ACTIVE' && ! $isCanceled && $endDate && $endDate >= $today;
        if ($isActive) {
            if (strpos($paymentType, 'LIMITED') !== false || strpos($description, 'LIMITED') !== false) {
                $warrantyStatus = 'Limited Warranty';
            } elseif (strpos($paymentType, 'APPLECARE') !== false || strpos($description, 'APPLECARE') !== false) {
                $warrantyStatus = 'AppleCare';
            } else {
                $warrantyStatus = 'Supported';
            }
        } elseif ($endDate && $endDate < $today) {
            $warrantyStatus = 'Expired';
        } else {
            $warrantyStatus = 'Unknown';
        }

        return [
            'status' => $warrantyStatus,
            'end_date' => $endDate,
        ];
    }

    /**
     * Resolve age fields from AppleCare/Warranty dates.
     *
     * @param array $item
     * @param array $applecareStartDates
     * @param \DateTime $now
     * @return array
     */
    private function resolveWarrantyAgeData(array $item, array $applecareStartDates, DateTime $now)
    {
        $serialNumber = $item['serial_number'] ?? null;
        $sourceDate = null;
        $ageSource = 'none';

        if ($serialNumber && !empty($applecareStartDates[$serialNumber])) {
            $sourceDate = $applecareStartDates[$serialNumber];
            $ageSource = 'applecare_start_date';
        } elseif (!empty($item['est_mfg_date']) && $item['est_mfg_date'] !== 'Unknown') {
            $sourceDate = $item['est_mfg_date'];
            $ageSource = 'est_mfg_date';
        } elseif (!empty($item['purchase_date']) && $item['purchase_date'] !== 'Unknown') {
            $sourceDate = $item['purchase_date'];
            $ageSource = 'purchase_date';
        }

        if (!$sourceDate || !$sourceDateObj = date_create($sourceDate)) {
            return [
                'age_years' => null,
                'age_bucket' => 'Unknown',
                'age_source' => 'none',
                'age_reference_date' => null,
            ];
        }

        $interval = date_diff($now, $sourceDateObj);
        $ageYears = (int) $interval->format('%y');

        return [
            'age_years' => $ageYears,
            'age_bucket' => (string) $ageYears,
            'age_source' => $ageSource,
            'age_reference_date' => $sourceDateObj->format('Y-m-d'),
        ];
    }
} // END class Warranty_module
