<?php

use CFPropertyList\CFPropertyList;
use munkireport\processors\Processor;

class Warranty_processor extends Processor
{
    /**
     * Process data sent by postflight
     *
     * @param string data
     * @author abn290
     **/
    public function run($plist)
    {
        // If plist is empty, echo out error
        if ( ! $plist){
            throw new Exception("Error Processing Request: No property list found", 1);
        }

        $parser = new CFPropertyList();
        $parser->parse($plist, CFPropertyList::FORMAT_XML);
        $mylist = $parser->toArray();

        $model = Warranty_model::firstOrNew(['serial_number' => $this->serial_number]);

        // Update the expired date if it current date is beyond the warranty end date
        if ($model->end_date && $model->end_date < date('Y-m-d')){
            $mylist["status"] = "Expired";
        }

        // Process coverage end date
        if (array_key_exists("coverage_end_date", $mylist)) {
            $mylist["end_date"] = date('Y-m-d', $mylist["coverage_end_date"]);
        }

        // Process estimated manufactured date
        // Get machine model
        $serial_number = $this->serial_number;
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

                // These arrarys should never change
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

            // Check if mfg date is more than 4 years ago
            $four_years_ago = date('Y-m-d', strtotime(' - 4 years'));
            if ( $mfg_date < $four_years_ago ){
                // If it is, expire the warranty
                $mylist["status"] = "Expired";
            }
        }

        // The warranty module uses purchase date as manufactured date
        $mylist["est_mfg_date"] = $mfg_date;

        // Generate purchase date from Limited Warranty if there is no purchase date or if purchase and mfg date are the same
        $warranty_original = $model->getOriginal();
        if (array_key_exists("purchase_date", $warranty_original) && array_key_exists("status", $mylist)){
            $purchase_date = $warranty_original["purchase_date"];
            if ((is_null($purchase_date) || $purchase_date == $mfg_date) && $mylist["status"] == "Limited Warranty" && array_key_exists("end_date", $mylist) && ! is_null($mylist["end_date"])){
                $new_purchase_date = new DateTime($mylist["end_date"].' - 1 year');
                $mylist["purchase_date"] = $new_purchase_date->format('Y-m-d');
            }
        }

        // Option A: AppleCare wins for manufacturer date and current warranty status.
        $applecareData = $this->getApplecareAuthoritativeData($this->serial_number);
        if (!empty($applecareData)) {
            $mylist = array_merge($mylist, $applecareData);
        }

        // Persist derived age fields when schema supports them.
        $conn = Warranty_model::getConnectionResolver()->connection();
        $schema = $conn->getSchemaBuilder();
        $hasAgeFields = $schema->hasColumn('warranty', 'age_years')
            && $schema->hasColumn('warranty', 'age_bucket')
            && $schema->hasColumn('warranty', 'age_source')
            && $schema->hasColumn('warranty', 'age_reference_date');

        if ($hasAgeFields) {
            $ageData = $this->resolveAgeDataForSerial($this->serial_number, $mylist);
            $mylist = array_merge($mylist, $ageData);
        }

        $model->fill($mylist);
        $model->save();
    }

    /**
     * Resolve age fields with source priority:
     * AppleCare earliest startDateTime -> est_mfg_date -> purchase_date -> Unknown.
     *
     * @param string $serialNumber
     * @param array $warrantyData
     * @return array
     */
    private function resolveAgeDataForSerial($serialNumber, array $warrantyData)
    {
        $sourceDate = null;
        $ageSource = 'none';

        $conn = Warranty_model::getConnectionResolver()->connection();
        $schema = $conn->getSchemaBuilder();
        if ($schema->hasTable('applecare') && $schema->hasColumn('applecare', 'startDateTime')) {
            $applecareQuery = $conn->table('applecare')
                ->selectRaw('MIN(startDateTime) as start_date')
                ->where('serial_number', $serialNumber)
                ->whereNotNull('startDateTime');

            $applecareRow = $applecareQuery->first();
            if ($applecareRow && !empty($applecareRow->start_date)) {
                $sourceDate = $applecareRow->start_date;
                $ageSource = 'applecare_start_date';
            }
        }

        if (!$sourceDate && !empty($warrantyData['est_mfg_date']) && $warrantyData['est_mfg_date'] !== 'Unknown') {
            $sourceDate = $warrantyData['est_mfg_date'];
            $ageSource = 'est_mfg_date';
        } elseif (!$sourceDate && !empty($warrantyData['purchase_date']) && $warrantyData['purchase_date'] !== 'Unknown') {
            $sourceDate = $warrantyData['purchase_date'];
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

        $ageYears = (int) date_diff(date_create(), $sourceDateObj)->format('%y');

        return [
            'age_years' => $ageYears,
            'age_bucket' => (string) $ageYears,
            'age_source' => $ageSource,
            'age_reference_date' => $sourceDateObj->format('Y-m-d'),
        ];
    }

    /**
     * Get authoritative warranty values from AppleCare when available.
     *
     * @param string $serialNumber
     * @return array
     */
    private function getApplecareAuthoritativeData($serialNumber)
    {
        $conn = Warranty_model::getConnectionResolver()->connection();
        $schema = $conn->getSchemaBuilder();

        if (! $schema->hasTable('applecare')) {
            return [];
        }

        $data = [];

        // Manufacturer basis: earliest AppleCare start date.
        if ($schema->hasColumn('applecare', 'startDateTime')) {
            $startRow = $conn->table('applecare')
                ->selectRaw('MIN(startDateTime) as start_date')
                ->where('serial_number', $serialNumber)
                ->whereNotNull('startDateTime')
                ->first();

            if ($startRow && !empty($startRow->start_date)) {
                $applecareStartDate = date('Y-m-d', strtotime($startRow->start_date));
                $applecareEstimatedMfgDate = date('Y-m-d', strtotime($applecareStartDate . ' - 7 days'));
                $data['est_mfg_date'] = $applecareEstimatedMfgDate;
                $data['purchase_date'] = $applecareStartDate;
            }
        }

        // Current warranty status basis: active plan first, then primary, then latest end date.
        if (! $schema->hasColumn('applecare', 'status')
            || ! $schema->hasColumn('applecare', 'isCanceled')
            || ! $schema->hasColumn('applecare', 'endDateTime')) {
            return $data;
        }

        $selectColumns = ['status', 'isCanceled', 'endDateTime', 'paymentType', 'description'];
        if ($schema->hasColumn('applecare', 'is_primary')) {
            $selectColumns[] = 'is_primary';
        }

        $rows = $conn->table('applecare')
            ->select($selectColumns)
            ->where('serial_number', $serialNumber)
            ->get()
            ->map(function ($row) {
                return (array) $row;
            })
            ->toArray();

        if (empty($rows)) {
            return $data;
        }

        $today = date('Y-m-d');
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
            $mapped = $this->mapApplecareRowToWarrantyFields($selectedRow);
            $data['status'] = $mapped['status'];
            $data['end_date'] = $mapped['end_date'];
        }

        return $data;
    }

    /**
     * Convert AppleCare row values into warranty status/end_date.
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
}