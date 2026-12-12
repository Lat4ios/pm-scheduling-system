<?php
/*
 Preventive Maintenance Electronic System - single-file PHP application for XAMPP
 Put this file in C:\\xampp\\htdocs\\pm_schedule\\index.php, then open
 http://localhost/pm_schedule/
 The application uses PostgreSQL when DATABASE_URL is configured; local development can use pm_schedule_data.json.
*/
declare(strict_types=1);

// Optional Composer autoloader (no third-party packages are required).
$composerAutoload = __DIR__ . '/vendor/autoload.php';
if (is_file($composerAutoload)) { require_once $composerAutoload; }
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();
// All system timestamps and reminder dates use Ahmedabad, India time by default.
date_default_timezone_set(getenv('PM_TIMEZONE') ?: 'Asia/Kolkata');

// Keep the bundled JSON seed file read-only. All live application changes are
// stored separately, so normal saves never modify the original JSON supplied
// with the project. On Render, PM_DATA_DIR points to the persistent disk.
$configuredDataDirectory = trim((string)getenv('PM_DATA_DIR'));
$dataDirectory = rtrim($configuredDataDirectory !== '' ? $configuredDataDirectory : (__DIR__ . '/pm_data'), DIRECTORY_SEPARATOR);
if (!is_dir($dataDirectory) && !@mkdir($dataDirectory, 0775, true) && !is_dir($dataDirectory)) {
    throw new RuntimeException('Cannot create the application data directory: ' . $dataDirectory);
}
define('BUNDLED_DATA_FILE', __DIR__ . '/pm_schedule_data.json');
define('DATA_FILE', $dataDirectory . '/pm_schedule_data.json');
define('USER_PHOTO_DIR', $configuredDataDirectory !== '' ? $dataDirectory . '/pm_user_photos' : (__DIR__ . '/pm_user_photos'));
require_once __DIR__ . '/database.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
const APP_YEAR = 2026;
const USER_DESIGNATIONS = ['Technician', 'Operator', 'Engineer', 'Executive / Managers', 'QA', 'Administrator'];
const USER_STATIONS = ['FOL', 'EOL', 'CDP', 'PLATING', 'TEST', 'FACILITY'];
const PROCEDURE_MAX_BYTES = 10 * 1024 * 1024;
const PM_CALENDAR_YEARS = [2026, 2027];
const IMPORTED_CALENDAR_REVISION = 'dec-2026-and-2027-workbook-v1';
const SOURCE_REVISION = '2026-09-02-with-due-dates';
const SCHEDULE_REFERENCE_REVISION = '2026-10-21-excel-revision-2-full-frequency';
const RCD_FREQUENCY_REVISION = '2026-10-22-qh-only';
// Weeks 1-35 are closed from paper records; WW36 remains open for due-date entry.
const PAPER_RECORDS_COMPLETED_THROUGH = '2026-08-30';

function sourceRows(): array {
    return [
        ['WAFER MOUNTER(NITTO)','WMN-001','WWWMWWWMWWWMWWWMWWWMWWWHWWWMWWWMWWWMWWWMWWWMWWWMWWWH'],
        ['WAFER SAW (DFD 6362)','WSD-001','WWWMWWWMWWWMWWWMWWWMWWWHWWWMWWWMWWWMWWWQWWWMWWWMWWWA'],
        ['WAFER SAW (DFD 6240) TAIKO','RCD-001','-----------Q-----------H-----------Q-----------H----'],
        ['DWR 1722 (DISCO) WATER RECYCLING UNIT','WRD-001','---M---M---Q---M---M---H---M---M---Q---M---M---A---M'],
        ['UV CURE (LINTEC)','UVL-001','-----------Q-----------Q-----------Q-----------Q----'],
        ['DIE ATTACH -ASM AD838 -1','DBA - 001','MWWWMWWWMWWWMWWWMWWWHWWWMWWWMWWWMWWWMWWWMWWWHWWWMWWW'],
        ['DIE ATTACH -ASM AD838 -2','DBA - 002','WMWWWMWWWMWWWMWWWMWWWHWWWMWWWMWWWMWWWMWWWMWWWHWWWMWW'],
        ['DIE ATTACH -ASM AD838 -3','DBA - 003','WWMWWWMWWWMWWWMWWWMWWWHWWWMWWWMWWWMWWWMWWWMWWWHWWWMW'],
        ['DIE ATTACH -ASM AD838 -4','DBA - 004','WWWMWWWMWWWMWWWMWWWMWWWHWWWMWWWMWWWMWWWMWWWMWWWHWWWM'],
        ['DIE ATTACH -ASM AD838 -5','DBA - 005','WWWMWWWMWWWMWWWMWWWMWWWHWWWMWWWMWWWMWWWMWWWMWWWHWWWM'],
        ['REFLOW OVEN RO 832','ROA-001','WWWMWWWMWWWQWWWMWWWMWWWHWWWMWWWMWWWQWWWMWWWMWWWAWWWM'],
        ['DIE CURE OVEN (BLUE M 01)','OVB-001','---M---M---M---M---M---H---M---M---M---M---M---H---M'],
        ['PLASMA CLEANER - 1','PLV-001','WWWMWWWMWWWMWWWMWWWMWWWHWWWMWWWMWWWMWWWMWWWMWWWHWWWM'],
        ['FLUX CLEAN (SC 700)','FCG-001','WWWMWWWMWWWQWWWMWWWMWWWHWWWMWWWMWWWQWWWMWWWMWWWAWWWM'],
        ['WEDGE BONDER-AL WIRE (POWER C PLUS)','WBAK-001','WWWMWWWMWWWQWWWMWWWMWWWHWWWMWWWMWWWQWWWMWWWMWWWAWWWM'],
        ['BALL BONDER KS','WBK-001','WWWMWWWMWWWQWWWMWWWMWWWHWWWMWWWMWWWQWWWMWWWMWWWAWWWM'],
    ];
}

function normalizePattern(string $pattern): array {
    $chars = preg_split('//u', $pattern, -1, PREG_SPLIT_NO_EMPTY);
    $out = [];
    foreach ($chars as $char) {
        if (count($out) >= 52) break;
        $out[] = in_array($char, ['W','M','Q','H','A'], true) ? $char : '';
    }
    return array_pad($out, 52, '');
}

function plannedDueDates(): array {
    return ['WMN-001'=>'2026-09-09','WSD-001'=>'2026-09-04','RCD-001'=>'2026-09-20','WRD-001'=>'2026-09-27','UVL-001'=>'2026-09-28','DBA - 001'=>'2026-09-07','DBA - 002'=>'2026-09-08','DBA - 003'=>'2026-09-02','DBA - 004'=>'2026-09-03','DBA - 005'=>'2026-09-05','ROA-001'=>'2026-09-05','OVB-001'=>'2026-09-18','PLV-001'=>'2026-09-03','FCG-001'=>'2026-09-08','WBAK-001'=>'2026-09-04','WBK-001'=>'2026-09-08'];
}

function plannedFrequencies(): array {
    return ['WMN-001'=>'W','WSD-001'=>'W','RCD-001'=>'Q','WRD-001'=>'H','UVL-001'=>'Q','DBA - 001'=>'W','DBA - 002'=>'W','DBA - 003'=>'W','DBA - 004'=>'W','DBA - 005'=>'W','ROA-001'=>'W','OVB-001'=>'M','PLV-001'=>'W','FCG-001'=>'W','WBAK-001'=>'W','WBK-001'=>'W'];
}

function plvChecklistItems(): array {
    $weeklyMonthlyHalf=['W','M','H']; $monthlyHalf=['M','H']; $half=['H'];
    return [
        1=>['item'=>'INDICATOR LIGHT — Check the status of the machine indicator light. Replace it promptly if damaged.','levels'=>$weeklyMonthlyHalf],
        2=>['item'=>'INNER CHAMBER CLEANING — Use the standard PM program to clean the inner chamber.','levels'=>$weeklyMonthlyHalf],
        3=>['item'=>'EJECTOR ROD — Check whether the ejector rod is deformed. Replace it promptly if deformation is found.','levels'=>$weeklyMonthlyHalf],
        4=>['item'=>'EXHAUST OIL LEAKAGE — Open the vacuum pump in manual mode to evacuate the reaction chamber. Close the vacuum pump and check whether the pressure rises by more than 0.1 Torr within 30 seconds. Confirm the condition of the reaction-chamber sealing ring and air tubing.','levels'=>$monthlyHalf],
        5=>['item'=>'CHAMBER LEAK — Check the exhaust for oil leakage. Stop and repair any leak promptly. Loosen the relief screw, drain the waste oil from the pump, then reinstall and tighten the screw (oil pump only).','levels'=>$monthlyHalf],
        6=>['item'=>'PUMP OIL LEVEL — Make sure the oil level is above one-half. If it is low, refill it to two-thirds of the oil-level mark (oil pump only).','levels'=>$monthlyHalf],
        7=>['item'=>'FEED BELT — Check the condition of the feed belt (VSP-88D PRO1 only).','levels'=>$monthlyHalf],
        8=>['item'=>'GASKET — Check sealing tightness. Replace the gasket if damaged or defective.','levels'=>$half],
        9=>['item'=>'OIL MIST TRAP — Replace the oil mist trap if it is seriously leaking.','levels'=>$half],
        10=>['item'=>'VACUUM PUMP — Drain the residual oil, add new oil to the lower oil-level limit, and run the cleaning procedure. Repeat two or three times until the discharged oil returns to its normal color, then fill to two-thirds of the oil-level mark.','levels'=>$half],
        11=>['item'=>'FILTER CHECK — Check whether the inlet filter is contaminated and replace it when necessary.','levels'=>$half],
        12=>['item'=>'CAVITY ORBIT — Check the track-wall condition and confirm that the inner wall is smooth (VSP-88D PRO1 only).','levels'=>$half],
        13=>['item'=>'DRIVE BELT, DRIVE SHAFT AND GEAR — Check the transmission shaft and gear condition and confirm they are not damaged (VSP-88D PRO1 only).','levels'=>$half],
        14=>['item'=>'ESD RESISTANCE — Confirm: (1) rail-to-loader resistance is below 10 ohms; (2) rail-to-unloader resistance is below 10 ohms; (3) loader-to-unloader resistance is below 10 ohms (VSP-88H excepted); and (4) ground-to-chamber-door lock-latch resistance is below 10 ohms.','levels'=>$half],
    ];
}

function plvChecklistForFrequency(string $frequency): array {
    return array_filter(plvChecklistItems(),fn($row)=>checklistItemAppliesToFrequency($row['levels']??[],$frequency));
}

function checklistItemAppliesToFrequency(array $itemFrequencies, string $scheduledFrequency): bool {
    // Higher-level PM includes every lower-frequency checklist:
    // M=W+M, Q=W+M+Q, H=W+M+Q+H, A=all.
    $rank=['W'=>1,'M'=>2,'Q'=>3,'H'=>4,'A'=>5];
    if (!isset($rank[$scheduledFrequency])) return false;
    $lowestRequiredRank=null;
    foreach ($itemFrequencies as $frequency) {
        if (isset($rank[$frequency])) $lowestRequiredRank=$lowestRequiredRank===null ? $rank[$frequency] : min($lowestRequiredRank,$rank[$frequency]);
    }
    return $lowestRequiredRank!==null && $lowestRequiredRank<=$rank[$scheduledFrequency];
}

function powerCPlusChecklistItems(): array {
    $all=['W','M','Q','H','A']; $monthlyUp=['M','Q','H','A']; $quarterlyUp=['Q','H','A']; $halfYearlyUp=['H','A']; $annual=['A'];
    return [
        ['item'=>'Replace Wire Guide Sleeve of Bond Head and Dereeler','levels'=>$all],
        ['item'=>'Clean Transport and Handler Assemblies and Magazine Handlers','levels'=>$all],
        ['item'=>'Clean Dereeler Rollers','levels'=>$monthlyUp],
        ['item'=>'Forcer Calibration and Force Check (Bond Head Tab)','levels'=>$monthlyUp],
        ['item'=>'Clean Bond Head Wire Clamp Jaws','levels'=>$quarterlyUp],
        ['item'=>'Check Emergency Stop Switch Circuitry','levels'=>$halfYearlyUp],
        ['item'=>'Clean Electronics Cabinet','levels'=>$monthlyUp],
        ['item'=>'Clean Motion Module Drive Card Cage Assembly','levels'=>$monthlyUp],
        ['item'=>'Clean Transport Card Cage Assembly','levels'=>$monthlyUp],
        ['item'=>'Clean Pneumatics Panel Assembly','levels'=>$monthlyUp],
        ['item'=>'Check Moving Gripper Lubrication','levels'=>$monthlyUp],
        ['item'=>'Check Clamp Station Lubrication','levels'=>$monthlyUp],
        ['item'=>'Inspect Input Indexer for Wear and Damage','levels'=>$monthlyUp],
        ['item'=>'Inspect Output Indexer for Wear and Damage','levels'=>$monthlyUp],
        ['item'=>'Inspect Clamp Motor for Wear and Damage','levels'=>$monthlyUp],
        ['item'=>'Inspect Input Pusher for Wear and Damage','levels'=>$halfYearlyUp],
        ['item'=>'Inspect Magazine Handler Load Trays for Wear and Damage','levels'=>$halfYearlyUp],
        ['item'=>'Magnification Calibration (Optical System Tab)','levels'=>$annual],
        ['item'=>'Limits Calibration (Positioning System Tab)','levels'=>$annual],
        ['item'=>'Bond Head Light Intensity Calibration (Optical System Tab)','levels'=>$annual],
        ['item'=>'Check Voltages','levels'=>$annual],
        ['item'=>'Clean Operator Controls Assembly (Trackball, Control Panel and Keyboard)','levels'=>$annual],
        ['item'=>'Replace Wire Feed Sensor Tension Spring','levels'=>$annual],
        ['item'=>'Clean Buffer Sensor Plates','levels'=>$annual],
        ['item'=>'Lubricate X-Axis Bearings','levels'=>$annual],
        ['item'=>'Lubricate Y-Axis Bearings','levels'=>$annual],
        ['item'=>'Lubricate Z-Tower','levels'=>$annual],
        ['item'=>'Lubricate Input Pusher Linear Bearing','levels'=>$annual],
    ];
}

function powerNexxChecklistItems(): array {
    $all=['W','M','Q','H','A']; $monthlyUp=['M','Q','H','A']; $quarterlyUp=['Q','H','A']; $halfYearlyUp=['H','A']; $annual=['A'];
    return [
        ['item'=>'Clean Wire Feed Air Guide','levels'=>$all],
        ['item'=>'Clean MMI and Mouse','levels'=>$all],
        ['item'=>'Examine and Clean Monitor','levels'=>$all],
        ['item'=>'Examine EFO Setup and Condition','levels'=>$all],
        ['item'=>'Clean XY Amplifier Filter (Non-Cleanroom Environment)','levels'=>$all],
        ['item'=>'Clean Z-Node Filter (Non-Cleanroom Environment)','levels'=>$all],
        ['item'=>'Replace Magazine Stop Buttons','levels'=>$all],
        ['item'=>'Examine Heater Block and Check Bonding Temperature','levels'=>$all],
        ['item'=>'Test Emergency OFF Switch Function','levels'=>$all],
        ['item'=>'Clean Wire Clamp Jewels','levels'=>$all],
        ['item'=>'Check Cable Connections','levels'=>$monthlyUp],
        ['item'=>'Z-Axis Calibration','levels'=>$monthlyUp],
        ['item'=>'Check Power Supply Voltage','levels'=>$monthlyUp],
        ['item'=>'Clean All Electrical Connection Areas','levels'=>$monthlyUp],
        ['item'=>'Check Wire Feed System','levels'=>$monthlyUp],
        ['item'=>'Clean Wire Feed System','levels'=>$monthlyUp],
        ['item'=>'Check Bonding Head Alignment','levels'=>$monthlyUp],
        ['item'=>'Check Bonding Head Calibration','levels'=>$monthlyUp],
        ['item'=>'Clean Bonding Head','levels'=>$monthlyUp],
        ['item'=>'Check Ultrasonic Frequency','levels'=>$monthlyUp],
        ['item'=>'Check Ultrasonic Amplitude','levels'=>$monthlyUp],
        ['item'=>'Check Transducer / USG Impedance','levels'=>$monthlyUp],
        ['item'=>'Check Thermosonic Power','levels'=>$monthlyUp],
        ['item'=>'Clean Thermosonic Welder','levels'=>$monthlyUp],
        ['item'=>'Check Vision System Alignment','levels'=>$monthlyUp],
        ['item'=>'Clean Vision System','levels'=>$monthlyUp],
        ['item'=>'Check Vision System Focus','levels'=>$monthlyUp],
        ['item'=>'Check Air Pressure Label and Gauge Condition','levels'=>$monthlyUp],
        ['item'=>'Check Vacuum Pressure Label and Gauge Condition','levels'=>$monthlyUp],
        ['item'=>'Check and Clean Sensors as Needed','levels'=>$monthlyUp],
        ['item'=>'Check Gas Pressure Label and Gauge Condition','levels'=>$monthlyUp],
        ['item'=>'Clean Window Clamp and Heater Block','levels'=>$monthlyUp],
        ['item'=>'Check for Proper Grounding','levels'=>$monthlyUp],
        ['item'=>'Inspect Air and Vacuum Hoses','levels'=>$quarterlyUp],
        ['item'=>'Inspect Attaching Hardware and Connectors','levels'=>$quarterlyUp],
        ['item'=>'Check Card Cage Air Filter and Replace as Needed','levels'=>$quarterlyUp],
        ['item'=>'Clean XY Amplifier Filter (Cleanroom)','levels'=>$quarterlyUp],
        ['item'=>'Examine Heater Block and Window Clamper for Damage','levels'=>$quarterlyUp],
        ['item'=>'Clean Z-Node (Cleanroom)','levels'=>$quarterlyUp],
        ['item'=>'Check DC Outputs','levels'=>$halfYearlyUp],
        ['item'=>'Check Z Encoder Signal Amplitude','levels'=>$halfYearlyUp],
        ['item'=>'Check Transducer Alignment','levels'=>$halfYearlyUp],
        ['item'=>'Clean X and Y Servo Motors','levels'=>$halfYearlyUp],
        ['item'=>'Examine and Replace Power Supply Fan Filters','levels'=>$halfYearlyUp],
        ['item'=>'Check X and Y Motor Cooling Air Tubing Condition','levels'=>$halfYearlyUp],
        ['item'=>'Lubricate X Slide, Front Y and Rear Y Slide Bearings','levels'=>$annual],
        ['item'=>'Lubricate Rear Y Coupling Bearing','levels'=>$annual],
        ['item'=>'Check Ground Strap','levels'=>$annual],
    ];
}

function ad838ChecklistItems(): array {
    // Frequency assignments are taken directly from DBA-001.xlsx:
    // items 1-9 Weekly, items 10-17 Monthly, and items 18-28 Half-Yearly.
    return [
        ['item'=>'Cleaning M/C','levels'=>['W']],
        ['item'=>'Pick & Place Bond Force','levels'=>['W']],
        ['item'=>'Missing Die Sensor','levels'=>['W']],
        ['item'=>'Bond Head Touch Sensor','levels'=>['W']],
        ['item'=>'Ejector Cap Vacuum Rubber Band','levels'=>['W']],
        ['item'=>'Cleaning Ejector Cap','levels'=>['W']],
        ['item'=>'Check PR Light','levels'=>['W']],
        ['item'=>'Check Furnace Temperature Setting','levels'=>['W']],
        ['item'=>'Cleaning of Oven Exhaust Pipes','levels'=>['W']],
        ['item'=>'Check and Adjust Bond Head Horizontal Leveling','levels'=>['M']],
        ['item'=>'Index Clamp and Roller Track','levels'=>['M']],
        ['item'=>'Emergency Stop','levels'=>['M']],
        ['item'=>'Clean Ion Fans','levels'=>['M']],
        ['item'=>'Check and Clean Metal Clamp','levels'=>['M']],
        ['item'=>'Check the Wafer Table Anti-Reverse Device','levels'=>['M']],
        ['item'=>'Check Oven Temperature','levels'=>['M']],
        ['item'=>'Check Filter System Status and Confirm the Filter System Is Clear (Blockless)','levels'=>['M']],
        ['item'=>'Wafer Table PM / Chipstand Maintenance','levels'=>['H']],
        ['item'=>'Dispenser PM / Dispensing System Maintenance','levels'=>['H']],
        ['item'=>'Input & Output Elevator PM / Feed and Discharge System Maintenance','levels'=>['H']],
        ['item'=>'Dispenser Standby Force / Dispenser Pressure (300-400 g)','levels'=>['H']],
        ['item'=>'Dispenser Horizontal Leveling / Dispenser Level','levels'=>['H']],
        ['item'=>'Index Anvil Block Horizontal Leveling / Track Pad Horizontal Contrast (<= 100 um or 200 cnt)','levels'=>['H']],
        ['item'=>'Bond Force Calibration / Correction Bond Force','levels'=>['H']],
        ['item'=>'Oven PM / Stove Maintenance','levels'=>['H']],
        ['item'=>'Filter PM / Filter Care','levels'=>['H']],
        ['item'=>'Reflow Oven Steel Wire Tension Calibration / Correct the Steel-Wire Tightness in the Reflow Furnace','levels'=>['H']],
        ['item'=>'Replace the Filter Core / Replace Filter','levels'=>['H']],
    ];
}

function fcgSc700ChecklistItems(): array {
    return [
        ['item'=>'Check and Clean Filters and Strainers','levels'=>['W']],
        ['item'=>'Inspect and Clean Spray Nozzles for Clogging','levels'=>['W']],
        ['item'=>'Verify Air Pressure and Adjust if Necessary','levels'=>['W']],
        ['item'=>'Check Ultrasonic Transducers for Unusual Noise or Vibration','levels'=>['W']],
        ['item'=>'Wipe Down Exterior Surfaces to Remove Dust and Residues','levels'=>['W']],
        ['item'=>'Drain Tank if Required by the Process and Clean Debris','levels'=>['W']],
        ['item'=>'Inspect Electrical Connections for Looseness or Corrosion','levels'=>['M']],
        ['item'=>'Check the Control Panel for Error Codes or Warning Indicators','levels'=>['M']],
        ['item'=>'Test Safety Devices, Emergency Stop and Alarms','levels'=>['M']],
        ['item'=>'Inspect Tank Lining for Wear, Cracks or Leaks','levels'=>['M']],
        ['item'=>'Verify Water Level and Replenishment System','levels'=>['M']],
        ['item'=>'Lubricate Moving Parts as Specified in the Lubrication Chart','levels'=>['M']],
        ['item'=>'Measure and Record Ultrasonic Power Output to Detect Degradation','levels'=>['Q']],
        ['item'=>'Inspect and Tighten Mechanical Fasteners, Frame, Mounts and Covers','levels'=>['Q']],
        ['item'=>'Test Heating Elements for Correct Operation and Uniform Heating','levels'=>['Q']],
        ['item'=>'Check Insulation Resistance of Electrical Components','levels'=>['Q']],
        ['item'=>'Inspect Pneumatic System, Hoses, Valves and Pressure Regulators','levels'=>['Q']],
        ['item'=>'Perform Partial Calibration of Temperature and Pressure Sensors','levels'=>['Q']],
        ['item'=>'Conduct Full Inspection of the Ultrasonic Generator, Including IGBT Modules, Capacitors and Cooling Fans','levels'=>['H']],
        ['item'=>'Replace Worn Filters, Gaskets and Seals','levels'=>['H']],
        ['item'=>'Check Vibration Isolators and Mounts','levels'=>['H']],
        ['item'=>'Oil or Grease Critical Bearings if Applicable','levels'=>['H']],
        ['item'=>'Inspect Water and Air Piping for Leaks and Corrosion','levels'=>['H']],
        ['item'=>'Verify Grounding and Electrical Safety Compliance','levels'=>['H']],
        ['item'=>'Perform Full System Calibration and Performance Testing','levels'=>['A']],
        ['item'=>'Replace Critical Wear Components, Including Degraded Transducers or Heating Elements','levels'=>['A']],
        ['item'=>'Perform Insulation Resistance and Dielectric Strength Testing','levels'=>['A']],
        ['item'=>'Drain and Thoroughly Deep-Clean Internal Tanks','levels'=>['A']],
        ['item'=>'Overhaul Pneumatic and Hydraulic Systems if Used','levels'=>['A']],
        ['item'=>'Inspect Structural Integrity of the Frame and Tank Welds','levels'=>['A']],
    ];
}

function roaR0832ChecklistItems(): array {
    return [
        ['item'=>'Inspect the Reflow Interior and Exterior for Dust, Debris or Contamination and Clean as Needed','levels'=>['W']],
        ['item'=>'Check Exhaust-System Filters, Fans and Ducts; Clean or Replace Filters and Confirm Proper Airflow','levels'=>['W']],
        ['item'=>'Inspect Control-Panel Buttons, Displays and Indicators; Clean or Replace Components as Needed','levels'=>['W']],
        ['item'=>'Check Cooling-System Fans, Filters and Heat Exchangers; Clean or Replace Components as Needed','levels'=>['M']],
        ['item'=>'Verify Temperature-Control Accuracy and Stability Using a Temperature Profiler or Thermocouples','levels'=>['M']],
        ['item'=>'Inspect Conveyor Belts, Chains and Rollers; Lubricate or Replace Components as Needed','levels'=>['M']],
        ['item'=>'Thoroughly Clean the Reflow Interior, Heating Elements, Cooling System and Conveyor System','levels'=>['Q']],
        ['item'=>'Replace Worn or Damaged Components Such as Heating Elements, Fans or Filters','levels'=>['Q']],
        ['item'=>'Verify Reflow Performance and Temperature Uniformity After Maintenance','levels'=>['Q']],
        ['item'=>'Perform a Comprehensive Inspection of Electrical, Mechanical and Software Components','levels'=>['H']],
        ['item'=>'Perform a Major Overhaul, Including Replacement of Critical Components and Refurbishment of Worn Parts','levels'=>['A']],
    ];
}

function uvlRad2000ChecklistItems(): array {
    return [
        ['item'=>'External Machine Body Cleaning','levels'=>['Q']],
        ['item'=>'Wafer Ring mounting cleaning','levels'=>['Q']],
        ['item'=>'UV lamp Calibration(change the lamp after 1000H)','levels'=>['Q']],
        ['item'=>'Safety Lock Sensor Inspection','levels'=>['Q']],
        ['item'=>'ESD Ground wire','levels'=>['Q']],
    ];
}

function ovbBlueMChecklistItems(): array {
    return [
        ['item'=>'Check the connecting and the data ofthermocouple.', 'levels'=>['M']],
        ['item'=>'The supreme limit data should set in 180. And check whether it can work normally.', 'levels'=>['M']],
        ['item'=>'Check whether air switch is ok(Unplug the pipe to stop heating immediately)', 'levels'=>['M']],
        ['item'=>'5S to the whole machine surfaces', 'levels'=>['M']],
        ['item'=>'Check ESD wiring is OK', 'levels'=>['M']],
        ['item'=>'Check that the temperature curve on the monitoring computer is the same as the set curve.', 'levels'=>['H']],
        ['item'=>'5S to the whole machine', 'levels'=>['H']],
        ['item'=>'Use fine sand to remove rust and oil from home and abroad ,and se alcohol to clean the dust.', 'levels'=>['H']],
        ['item'=>'Confirm the resistance between equipment magazine support and earth less than 1Ω.', 'levels'=>['H']],
        ['item'=>'Check the status of seal strip', 'levels'=>['H']],
        ['item'=>'Clean and maintenance motor and fan and', 'levels'=>['H']],
        ['item'=>'Shut power and check the heater.', 'levels'=>['H']],
    ];
}

function wmnNelMsa840ChecklistItems(): array {
    return [
        ['item'=>'Roller','levels'=>['W']],
        ['item'=>'Table Flatness','levels'=>['W']],
        ['item'=>'C-Blade Status','levels'=>['M']],
        ['item'=>'C-Blade Position','levels'=>['M']],
        ['item'=>'Blade Spring','levels'=>['M']],
        ['item'=>'Wafer Ring Vacuum Pad','levels'=>['M']],
        ['item'=>'Tape Lock Function','levels'=>['M']],
        ['item'=>'Cleaning Ionizer System','levels'=>['M']],
        ['item'=>'Table Vacuum Pad','levels'=>['H']],
        ['item'=>'Rubber Belt','levels'=>['H']],
        ['item'=>'Air Pipe','levels'=>['H']],
        ['item'=>'Table Heating Function','levels'=>['H']],
        ['item'=>'Check for Loose Screws','levels'=>['H']],
        ['item'=>'Change C-Blade','levels'=>['H']],
    ];
}

function wrdDwr1722ChecklistItems(): array {
    return [
        ['item'=>'Air Supply Pressure — Confirm It Is Within the Specified Range','levels'=>['M']],
        ['item'=>'Water Supply — Check Water Quality and Confirm There Is No Black Residue','levels'=>['M']],
        ['item'=>'Water Supply — Check Piping for Water Leakage','levels'=>['M']],
        ['item'=>'Cutting Water — Check Specific Resistance After Processing (Greater Than 12 Mohm-cm)','levels'=>['M']],
        ['item'=>'Cutting Water — Check Temperature (20-25 °C)','levels'=>['M']],
        ['item'=>'Spindle Cooling Water — Check Temperature (20-25 °C)','levels'=>['M']],
        ['item'=>'CC Filter Check','levels'=>['Q']],
        ['item'=>'Micro Filter Check','levels'=>['Q']],
        ['item'=>'RO Filter Check','levels'=>['Q']],
        ['item'=>'Tank Cleaning','levels'=>['Q']],
        ['item'=>'Air Clean Unit Cleaning','levels'=>['A']],
        ['item'=>'ESD — Check Machine Grounding Connections','levels'=>['M']],
    ];
}

function wsdDfd6362ChecklistItems(): array {
    return [
        ['item'=>'Clean the X-Axis Bellows','levels'=>['W']],
        ['item'=>'Clean the Cutting and Spinner Table','levels'=>['W']],
        ['item'=>'Check Revolving Arm Status','levels'=>['W']],
        ['item'=>'Check Spinner-Table Original Position and Up/Down Movement','levels'=>['W']],
        ['item'=>'Check Spindle Rotation','levels'=>['W']],
        ['item'=>'Check Frame-Clamp Condition','levels'=>['W']],
        ['item'=>'Check Water-Leakage System','levels'=>['M']],
        ['item'=>'Clean and Check Water-Nozzle Status','levels'=>['M']],
        ['item'=>'Measure Circular Wafer-Table Planarity','levels'=>['M']],
        ['item'=>'Check C/T Vacuum (kPa) and Confirm Status Is Below -60','levels'=>['M']],
        ['item'=>'Check Flange Runout','levels'=>['M']],
        ['item'=>'Check and Clean Water Drainage','levels'=>['M']],
        ['item'=>'Check Focus','levels'=>['M']],
        ['item'=>'Check Spindle Cooling-Water Path','levels'=>['Q']],
        ['item'=>'Check Complete I/O Chains','levels'=>['Q']],
        ['item'=>'Sweep and Clean Machine Inner Parts','levels'=>['Q']],
        ['item'=>'Clean Oil Pan','levels'=>['H']],
        ['item'=>'Check Flange-Surface Thrust-Direction Runout','levels'=>['H']],
        ['item'=>'Clean X-Axis Guide Area','levels'=>['H']],
        ['item'=>'Check Camera Magnification Offset','levels'=>['H']],
        ['item'=>'Check EMO Operation','levels'=>['H']],
        ['item'=>'Grease Y/Z and Elevator-Axis Guides and Ball Screws','levels'=>['H']],
        ['item'=>'Check Flow-Rate Sensor Height','levels'=>['H']],
        ['item'=>'Clean Water Flowmeter','levels'=>['H']],
        ['item'=>'Clean Vacuum Ejector','levels'=>['A']],
        ['item'=>'Check Spindle Carbon Brush','levels'=>['A']],
        ['item'=>'Check Halogen Lamp','levels'=>['A']],
    ];
}

function rcdDfd6240ChecklistItems(): array {
    return [
        ['item'=>'Clean Chuck-Table Surface and Metal Base','levels'=>['Q']],
        ['item'=>'Clean Taiko Chuck Table','levels'=>['Q']],
        ['item'=>'Clean Taiko UV Unit','levels'=>['Q']],
        ['item'=>'Clean Dust Box','levels'=>['Q']],
        ['item'=>'Clean Water Bellows','levels'=>['Q']],
        ['item'=>'Clean Push-Pull Arm Assembly','levels'=>['Q']],
        ['item'=>'Clean Rotary Arm Assembly','levels'=>['Q']],
        ['item'=>'Clean OPO Roller Assembly','levels'=>['Q']],
        ['item'=>'Clean Linear Arm','levels'=>['Q']],
        ['item'=>'Clean Spindle','levels'=>['Q']],
        ['item'=>'Clean Drain-Water Tank and Overflow Sensors','levels'=>['Q']],
        ['item'=>'Check Non-Contact Set-Up Sensor; Bar Graph Must Be Green (100% ±2%, 4.9-5.1 V)','levels'=>['Q']],
        ['item'=>'Check BBD Sensor at 10% ±5% Sensitivity Before and After PM for Z1 and Z2','levels'=>['Q']],
        ['item'=>'Clean Table Base and Water Clamper','levels'=>['Q']],
        ['item'=>'Check Harnessing of Y-Axis and Spindle Assembly','levels'=>['Q']],
        ['item'=>'Clean Spinner Table and Chamber','levels'=>['Q']],
        ['item'=>'Check Water and Air Curtain','levels'=>['Q']],
        ['item'=>'Clean Spray Nozzle','levels'=>['Q']],
        ['item'=>'Check Chuck-Table Air Blow','levels'=>['Q']],
        ['item'=>'Perform Chuck-Table Bubble Test','levels'=>['Q']],
        ['item'=>'Check Spindle Carbon Brush (≤33 Ohms Between Spindle Shaft and Machine Body)','levels'=>['Q']],
        ['item'=>'Check Gauges and Meters','levels'=>['Q']],
        ['item'=>'Check Spindle Coolant Flow-Rate Sensor','levels'=>['Q']],
        ['item'=>'Record High-Pressure Gauge Reading','levels'=>['Q']],
        ['item'=>'Check Lower-Arm Vacuum Sensor','levels'=>['Q']],
        ['item'=>'Check Chuck-Table Vacuum Sensor','levels'=>['Q']],
        ['item'=>'Check Cutting-Water Flow Sensor','levels'=>['Q']],
        ['item'=>'Check Upper-Arm Vacuum Sensor','levels'=>['Q']],
        ['item'=>'Check Spinner Vacuum Sensor','levels'=>['Q']],
        ['item'=>'Check Main Air-Pressure Sensor','levels'=>['Q']],
        ['item'=>'Check Tower Light','levels'=>['Q']],
        ['item'=>'Check UV Sensor','levels'=>['Q']],
        ['item'=>'Check UV Lamp','levels'=>['Q']],
        ['item'=>'Lubricate X-Axis Linear-Guide Bearing and Lead Screw','levels'=>['H']],
        ['item'=>'Lubricate Y-Axis Linear-Guide Bearing and Lead Screw','levels'=>['H']],
        ['item'=>'Lubricate Z-Axis Linear-Guide Bearing and Lead Screw','levels'=>['H']],
        ['item'=>'Lubricate Microscope-Axis Ball Bearing and Lead Screw','levels'=>['H']],
        ['item'=>'Lubricate Elevator Axis','levels'=>['H']],
        ['item'=>'Lubricate Front and Rear Frame-Centering Axis Guides','levels'=>['H']],
        ['item'=>'ESD — Check Machine Grounding Connections','levels'=>['Q']],
    ];
}

function checklistPrefixModelMap(): array {
    return [
        'DBA'=>'AD838','FCG'=>'SC700','FCA'=>'SC700','PLV'=>'VSP-88D PRO1 NEO',
        'ROA'=>'R0832','UVL'=>'RAD-2000m/12','WMN'=>'NEL MSA840VIII',
        'WRD'=>'DWR1722','WSD'=>'DFD6362','RCD'=>'DFD6240',
    ];
}

function initialChecklistTemplates(): array {
    $items=[]; foreach (plvChecklistItems() as $number=>$row) $items[]=['id'=>$number,'check_item'=>$row['item'],'frequencies'=>$row['levels']];
    return [['id'=>1,'model_number'=>'VSP-88D PRO1 NEO','items'=>$items]];
}

function normalizedMachineId(string $machineId): string { return strtoupper((string)preg_replace('/\s+/','',trim($machineId))); }
function modelNumberForMachineId(array $data, string $machineId): string {
    $wanted=normalizedMachineId($machineId);
    foreach (($data['aux_information']??[]) as $row) { $values=normalizeAuxInformationRow($row['values']??[]); if (normalizedMachineId($values[0])===$wanted) return trim($values[7]); }
    return '';
}
function findChecklistTemplateByModel(array $data, string $modelNumber): ?array {
    foreach (($data['checklist_templates']??[]) as $template) if (strcasecmp(trim((string)($template['model_number']??'')),trim($modelNumber))===0) return $template;
    return null;
}
function findChecklistTemplate(array $data, string $machineId): ?array {
    $normalized=normalizedMachineId($machineId);
    foreach (checklistPrefixModelMap() as $prefix=>$templateModel) {
        if (str_starts_with($normalized,$prefix.'-')) return findChecklistTemplateByModel($data,$templateModel);
    }
    $modelNumber=modelNumberForMachineId($data,$machineId);
    return $modelNumber==='' ? null : findChecklistTemplateByModel($data,$modelNumber);
}

function renderMissingPmChecklist(array $data, array $latestChecklists, array $log, string $machineId, bool $hasCompletion = true): void {
    $frequency = (string)($log['frequency'] ?? '');
    $key = (int)($log['equipment_id'] ?? 0).':'.$frequency;
    $recent = $latestChecklists[$key] ?? null;
    $template = findChecklistTemplate($data, $machineId);
    $templateItems = array_column(array_filter($template['items'] ?? [], fn($item) =>
        checklistItemAppliesToFrequency($item['frequencies'] ?? [], $frequency)), 'check_item');
    if (!empty($log['closeout_reference_items'])) {
        $items = $log['closeout_reference_items'];
        $source = 'Checklist items captured at administrative closeout. Individual results were not recorded in e-PM.';
    } elseif ($recent && ($hasCompletion || !$templateItems)) {
        $items = array_column($recent['checklist'], 'item');
        $source = 'Most recent log sheet for this machine and frequency ('.$recent['year'].' WW'.sprintf('%02d',$recent['week']).').';
    } else {
        $items = $templateItems;
        $source = 'Current checklist template for model '.($template['model_number'] ?? '').' ('.frequencyName($frequency).' PM).';
    }
    ?>
    <?php if ($hasCompletion): ?><p>This completion has no saved checklist results.</p><?php endif; ?>
    <?php if ($items): ?>
    <h4>Reference Checklist</h4>
    <p><?=e($source)?></p>
    <table class="due-table record-checklist">
     <thead><tr><th>No.</th><th>Check Item</th><th>Result</th><th>Remarks</th></tr></thead>
     <tbody>
      <?php foreach ($items as $index => $item): ?>
      <tr><td><?=$index+1?></td><td><?=e((string)$item)?></td><td></td><td></td></tr>
      <?php endforeach; ?>
     </tbody>
    </table>
    <?php else: ?>
    <p>No reference checklist is available for this machine and frequency.</p>
    <?php endif;
}

function advanceToPreviousScheduleDay(DateTimeImmutable $date): DateTimeImmutable {
    $weekday=(int)$date->format('N');
    // Saturday is an allowed PM day. Only Sunday advances to Saturday.
    if ($weekday===7) return $date->modify('-1 day');
    return $date;
}

function dueOccurrenceForWorkWeek(string $anchorDate, string $frequency, int $year, int $workWeek): ?string {
    if ($anchorDate==='' || !in_array($frequency,['W','M','Q','H','A'],true)) return null;
    $weekStart=(new DateTimeImmutable())->setISODate($year,$workWeek)->setTime(0,0);
    $weekEnd=$weekStart->modify('+6 days')->setTime(23,59,59);
    $occurrence=(new DateTimeImmutable($anchorDate))->setTime(0,0);
    if ($occurrence>$weekEnd) return null;
    $step=['W'=>'+7 days','M'=>'+4 weeks','Q'=>'+12 weeks','H'=>'+26 weeks','A'=>'+52 weeks'][$frequency];
    while ($occurrence<$weekStart) $occurrence=$occurrence->modify($step);
    $workingDate=advanceToPreviousScheduleDay($occurrence);
    return $workingDate>=$weekStart && $workingDate<=$weekEnd ? $workingDate->format('Y-m-d') : null;
}

function scheduleFromEnrollmentDate(string $enrollmentDate, array $frequencies, int $year): array {
    $weeks=calendarWeekCount($year); $schedule=array_fill(0,$weeks,''); $dueDates=array_fill(0,$weeks,'');
    // Fixed intervals prevent Monthly PM from extending beyond 28 days.
    $intervals=['W'=>1,'M'=>4,'Q'=>12,'H'=>26,'A'=>52];
    $firstOffsets=['W'=>0,'M'=>4,'Q'=>12,'H'=>26,'A'=>51];
    $priority=['W'=>1,'M'=>2,'Q'=>3,'H'=>4,'A'=>5];
    $start=(new DateTimeImmutable($enrollmentDate))->setTime(0,0);
    foreach ($frequencies as $frequency) {
        if (!isset($intervals[$frequency])) continue;
        for ($offset=$firstOffsets[$frequency];$offset<$weeks;$offset+=$intervals[$frequency]) {
            // Keep the recurrence anchored to its original cycle. Saturday
            // remains valid; Sunday advances to Saturday without causing drift.
            $cycleDate=$start->modify('+'.$offset.' weeks');
            $dueDate=advanceToPreviousScheduleDay($cycleDate); $isoYear=(int)$dueDate->format('o'); $week=(int)$dueDate->format('W');
            if ($isoYear!==$year || $week<1 || $week>$weeks) continue;
            $current=$schedule[$week-1];
            if ($current==='' || $priority[$frequency]>$priority[$current]) { $schedule[$week-1]=$frequency; $dueDates[$week-1]=$dueDate->format('Y-m-d'); }
        }
    }
    return ['schedule'=>$schedule,'due_dates'=>$dueDates];
}

/** Send one transactional email through Brevo's HTTPS API. */
function sendBrevoTransactionalEmail(string $recipient, string $recipientName, string $subject, string $textContent): array {
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        return ['ok'=>false, 'message'=>'Recipient email address is invalid.'];
    }
    if (!function_exists('curl_init')) {
        error_log('PM Brevo API error: PHP cURL extension is unavailable.');
        return ['ok'=>false, 'message'=>'PHP cURL is unavailable. Check the Docker build and redeploy.'];
    }

    $apiKey=trim((string)getenv('BREVO_API_KEY'));
    $fromEmail=trim((string)getenv('BREVO_FROM_EMAIL'));
    $fromName=trim((string)(getenv('BREVO_FROM_NAME') ?: 'PM Scheduling System'));
    $missing=[];
    if ($apiKey==='') $missing[]='BREVO_API_KEY';
    if (!filter_var($fromEmail,FILTER_VALIDATE_EMAIL)) $missing[]='BREVO_FROM_EMAIL (must be a verified Brevo sender)';
    if ($missing) return ['ok'=>false, 'message'=>'Missing or invalid Render environment setting(s): '.implode(', ',$missing).'.'];

    $payload=[
        'sender'=>['name'=>$fromName,'email'=>$fromEmail],
        'to'=>[['email'=>$recipient,'name'=>$recipientName]],
        'subject'=>$subject,
        'textContent'=>$textContent,
    ];
    $json=json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if ($json===false) return ['ok'=>false, 'message'=>'Could not encode the email request.'];

    $curl=curl_init('https://api.brevo.com/v3/smtp/email');
    if ($curl===false) return ['ok'=>false, 'message'=>'Could not initialize the HTTPS request to Brevo.'];
    curl_setopt_array($curl,[
        CURLOPT_POST=>true,
        CURLOPT_POSTFIELDS=>$json,
        CURLOPT_HTTPHEADER=>[
            'accept: application/json',
            'api-key: '.$apiKey,
            'content-type: application/json',
        ],
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>10,
        CURLOPT_TIMEOUT=>30,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,
    ]);
    $response=curl_exec($curl);
    $curlError=curl_error($curl);
    $httpCode=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($response===false) {
        error_log('PM Brevo API connection failed: '.$curlError);
        return ['ok'=>false, 'message'=>'Could not connect to Brevo over HTTPS: '.$curlError];
    }
    $decoded=json_decode((string)$response,true);
    if ($httpCode<200 || $httpCode>=300) {
        $detail=is_array($decoded) ? (string)($decoded['message']??$decoded['code']??'') : '';
        $detail=trim($detail);
        error_log('PM Brevo API rejected email. HTTP '.$httpCode.($detail!==''?': '.$detail:''));
        return ['ok'=>false, 'message'=>'Brevo API returned HTTP '.$httpCode.($detail!==''?': '.$detail:'.').' Check the API key, sender verification, and Brevo transactional email status.'];
    }
    return ['ok'=>true, 'message'=>'Email accepted by Brevo for '.$recipient.'. Check the inbox and spam folder.'];
}

function sendDueEmailNotifications(array &$data, bool $force=false): array {
    $today=date('Y-m-d');
    $todayDate=new DateTimeImmutable($today);
    $completed=[];
    foreach (($data['logs']??[]) as $log) {
        $completed[(int)($log['year']??APP_YEAR).'|'.(int)($log['equipment_id']??0).'|'.(int)($log['week']??0)]=true;
    }

    // Keep one delivery key per day, recipient and task so overdue items can recur daily.
    $stages=[7=>'7-DAY ADVANCE REMINDER',2=>'2-DAY ADVANCE REMINDER',0=>'DUE TODAY',-1=>'OVERDUE — OPEN UNTIL CLOSURE'];
    $pending=[];
    if (!isset($data['email_delivery']) || !is_array($data['email_delivery'])) $data['email_delivery']=[];

    // Include open items from earlier calendar years after the new year starts.
    foreach (PM_CALENDAR_YEARS as $year) {
        $weeks=calendarWeekCount($year);
        foreach (($data['equipment']??[]) as $eq) {
            $equipmentId=(int)($eq['id']??0);
            $yearEquipment=calendarEquipment($eq,$year);
            for ($week=1;$week<=$weeks;$week++) {
                [$frequency,$dueDate]=pmScheduleOccurrence($yearEquipment,$year,$week);
                if ($frequency==='' || $dueDate==='' || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$dueDate)) continue;
                if (isset($completed[$year.'|'.$equipmentId.'|'.$week])) continue;
                $daysRemaining=(int)$todayDate->diff(new DateTimeImmutable($dueDate))->format('%r%a');
                if (hasPmOverdueOverride($year, $week, $dueDate, $today)) continue;
                $stage=max(-1,$daysRemaining);
                if (!isset($stages[$stage])) continue;
                $taskKey=$year.'|'.$equipmentId.'|'.$dueDate.'|'.$stage;
                $pending[$stage][$taskKey]=[
                    'equipment_id'=>$equipmentId,
                    'week'=>$week,
                    'code'=>(string)($eq['code']??''),
                    'name'=>(string)($eq['name']??''),
                    'due_date'=>$dueDate,
                    'frequency'=>frequencyName($frequency),
                ];
            }
        }
    }

    $sent=0; $failed=0; $dueCount=0;
    foreach ($pending as $stage=>$tasks) $dueCount+=count($tasks);
    if ($force && !$pending) return ['sent'=>0,'failed'=>0,'due'=>0];

    foreach (($data['users']??[]) as $user) {
        $email=(string)($user['email']??'');
        if (($user['status']??'')!=='approved' || empty($user['email_notifications']) || !filter_var($email,FILTER_VALIDATE_EMAIL)) continue;
        $recipientScope = isStationEngineer($user) ? engineerStationScope($data, (array)($user['stations'] ?? [])) : null;
        foreach ($pending as $stage=>$tasks) {
            $undelivered=[];
            foreach ($tasks as $taskKey=>$task) {
                if ($recipientScope !== null && !isset($recipientScope['equipment'][$task['equipment_id']])) continue;
                $deliveryKey=$today.'|'.strtolower($email).'|'.$taskKey;
                if (!isset($data['email_delivery'][$deliveryKey])) $undelivered[$taskKey]=$task;
            }
            if (!$undelivered) continue;
            $stageLabel=$stages[$stage];
            $subject='PM '.$stageLabel.' - '.count($undelivered).' item(s)';
            $lines=[];
            foreach ($undelivered as $task) {
                $lines[]=$task['code'].' | '.$task['name'].' | Due date: '.$task['due_date'].' | '.$task['frequency'];
            }
            $message="Preventive Maintenance Reminder\n\nReminder type: ".$stageLabel."\n\n".implode("\n",$lines)."\n\nOpen PMs receive a daily reminder from the due date until closure.\n\nGenerated: ".date('d/m/Y H:i:s').' IST';
            $result=sendBrevoTransactionalEmail($email,(string)($user['name']??''),$subject,$message);
            if ($result['ok']) {
                $sent++;
                foreach ($undelivered as $taskKey=>$task) {
                    $deliveryKey=$today.'|'.strtolower($email).'|'.$taskKey;
                    $data['email_delivery'][$deliveryKey]=[
                        'timestamp'=>date('c'),'status'=>'sent','stage_days_before'=>(int)$stage,
                        'equipment_id'=>$task['equipment_id'],'week'=>$task['week'],'due_date'=>$task['due_date']
                    ];
                }
            } else {
                $failed++;
                error_log('PM Brevo API delivery failed for '.$email.': '.$result['message']);
            }
        }
    }
    return ['sent'=>$sent,'failed'=>$failed,'due'=>$dueCount];
}


/** Send a standalone Brevo API test message to the currently logged-in administrator. */
function sendBrevoTestEmail(string $recipient, string $recipientName='Administrator'): array {
    $message="This is a test email from the PM Scheduling System.\n\nIf you received this message, the Brevo API configuration is working.\n\nSent: ".date('d/m/Y H:i:s').' IST';
    $result=sendBrevoTransactionalEmail($recipient,$recipientName,'PM Scheduling System - Brevo API Test',$message);
    if (!$result['ok']) error_log('PM Brevo API test failed: '.$result['message']);
    return $result;
}


function auxInformationHeaders(): array {
    return ['Machine ID','Machine Name','Associated Process','Serial No','Category','Station','Location','Model Number','Manufacturing Date'];
}

function normalizeAuxInformationRow(array $row): array {
    if (count($row)>=10) array_splice($row,2,1);
    return array_pad(array_slice(array_map(fn($value)=>trim((string)$value),$row),0,9),9,'');
}

function auxInformationSource(): array {
    return [
        ['DBB-002','BESI SWITZERLAND AG','Die Attach','Epoxy Die bonder','9501821008513','Die Attach','FOL','UNIT 1','ESEC2100hsi','2025-12-01'],
        ['DBB-001','BESI SWITZERLAND AG','Die Attach','Epoxy Die bonder','9501821008512','Die Attach','FOL','UNIT 1','ESEC2100hsi','2025-12-01'],
        ['3OQ-001','QEZ MECHATRONIC SDN BHD','Automatic Optical Inspection','3rd Optical Inspection','25289PWB2000','Wirebond','FOL','UNIT 1','PWB2000','2025-07-01'],
        ['','OLYMPUS','Low Power Scope','Inspection scope','5C00872','Low Power Scope','QA','UNIT 1','SZ2-STU1','not avail'],
        ['','OLYMPUS','Low Power Scope','Inspection scope','5C00871','Low Power Scope','FOL','UNIT 1','SZ2-STU1','not avail'],
        ['','OLYMPUS','Measuring Scope','Measuring Scope','5E40800','Measuring Scope','QA','UNIT 1','STM7-LFA','not avail'],
        ['','MOTIC','Measuring Scope','Measuring Scope','4250002476','Measuring Scope','FOL','UNIT 1','MOTIC 5P EASY ZOOM','not avail'],
        ['WBAK-001','KULICKE & SOFFA PTE LTD','Wirebond','Aliminum Wedge bonder','PP225040009-2374606','Wirebond','FOL','UNIT 1','POWER-C PLUS','2025-05-23'],
        ['WBAK-002','KULICKE & SOFFA PTE LTD','Wirebond','Aliminum Wedge bonder','PP225040008-2374596','Wirebond','FOL','UNIT 1','POWER-C PLUS','2025-06-14'],
        ['PLV-001','VISION SEMICON CO.,LTD','Plasma','Direct Plasma Cleaner','VSPD250304','Plasma','FOL','UNIT 1','VSP-88D PRO1 NEO','2025-06-10'],
        ['PLV-002','VISION SEMICON CO.,LTD','Plasma','Direct Plasma Cleaner','VSPD250303','Plasma','FOL','UNIT 1','VSP-88D PRO1 NEO','2025-05-11'],
        ['','OLYMPUS','High Power Scope','Inspection scope','4G46101','High Power Scope','FOL','UNIT 1','MX63L-F','not avail'],
        ['WBK-001','KULICKE & SOFFA PTE LTD','Wirebond','Copper Wirebonder','PN111572-2378461','Wirebond','FOL','UNIT 1','POWERNEXX','2025-06-12'],
        ['WBK-002','KULICKE & SOFFA PTE LTD','Wirebond','Copper Wirebonder','PN11475-2378459','Wirebond','FOL','UNIT 1','POWERNEXX','2025-05-13'],
        ['WBJ-001','KAIJO CORPORATION','Wirebond','Copper Wirebonder','F19V0123','Wirebond','FOL','UNIT 1','FB-e20S','not avail'],
        ['','NORDSON TEST & INSPECTION','Shear and Pull Tester','Shear and Pull Tester','20009925','Shear and Pull Tester','FOL','UNIT 1','4000PXY(STELLAR) MAINFRAME  INC  XY','2025-05-01'],
        ['','NORDSON TEST & INSPECTION','Shear and Pull Tester','Shear and Pull Tester','20009825','Shear and Pull Tester','FOL','UNIT 1','4000PXY(STELLAR) MAINFRAME  INC  XY','2025-05-01'],
        ['XRN-001','NORDSON TEST & INSPECTION','X-ray','X ray Inspection','XQP228925','X-ray','FOL','UNIT 1','QUADRA\'S 5 PRO','2025-05-01'],
        ['OVB-001','THERMAL PRODUCT SOLUTION','Oven Curing','Epoxy Oven Curing','175032-02','Oven Curing','FOL','UNIT 1','DCI-336-KY-F4T','not avail'],
        ['FCG-001','GUANDONG ADVANCE SPRAY CLEANING TECHNOLOGY CO.,LTD','Flux cleaner','Solder Paste Flux Cleaner','250627006','Flux cleaner','FOL','UNIT 1','SC700','2025-06-30'],
        ['','NORDSON TEST & INSPECTION','Shear and Pull Tester','Shear and Pull Tester','20009725','Shear and Pull Tester','FOL','UNIT 1','4000PXY(STELLAR) MAINFRAME  INC  XY','2025-05-01'],
        ['','OLYMPUS','Low Power Scope','Inspection scope','4L01074','Low Power Scope','FOL','UNIT 1','SZ2-STU1','not avail'],
        ['','OLYMPUS','Low Power Scope','Inspection scope','5C00863','Low Power Scope','FOL','UNIT 1','SZ2-STU1','not avail'],
        ['DBA-002','ASM PACIFIC TECHNOLOGY','Die Attach','Epoxy Die bonder','AD838-02847-0976','Die Attach','FOL','UNIT 1','AD838','2011-05-01'],
        ['DBA-001','ASM PACIFIC TECHNOLOGY','Die Attach','Epoxy Die bonder','AD838-02849-0978','Die Attach','FOL','UNIT 1','AD838','2011-05-01'],
        ['','OLYMPUS','High Power Scope','Inspection scope','4G46099','High Power Scope','FOL','UNIT 1','MX63L-F','not avail'],
        ['DBA-005','ASM PACIFIC TECHNOLOGY','Die Attach','Solder Paste Die Bonder','AD838-08313-3858','Die Attach','FOL','UNIT 1','AD838','2020-08-01'],
        ['DBA-004','ASM PACIFIC TECHNOLOGY','Die Attach','Solder Paste Die Bonder','R0832-08408-3873','Die Attach','FOL','UNIT 1','AD838','2020-09-01'],
        ['DBA-003','ASM PACIFIC TECHNOLOGY','Die Attach','Solder Paste Die Bonder','AD838-08312-3857','Die Attach','FOL','UNIT 1','AD838','2020-08-01'],
        ['n/a','ASM PACIFIC TECHNOLOGY','VOC Filter','Solder Paste VOC Bonder','FLR-0001-0308','VOC Filter','FOL','UNIT 1','R0832','not avail'],
        ['ROA-001','ASM PACIFIC TECHNOLOGY','Oven Curing','Solder Paste VOC Bonder','R0832-0804-0055','Inline Reflow Oven','FOL','UNIT 1','R0832','2021-02-01'],
        ['2DG-001','GENESEM INC.','2D Marker','2D Marker','A4517','2D Marker','FOL','UNIT 1','GBMS-1000L','2025-06-05'],
        ['','OLYMPUS','High Power Scope','Inspection scope','4G46100','High Power Scope','CDP','UNIT 1','MX63L-F','not avail'],
        ['UVL-001','LINTEC CORPORATION','UV Cure','UV tape Curing','D11S001641','UV Cure','CDP','UNIT 1','RAD-2000m/12','2011-04-01'],
        ['WRD-001','DISCO CORPORATION','DI water recycling Unit','Water Recyle','NR3448','DI water recycling Unit','CDP','UNIT 1','DWR1722','2025-01-01'],
        ['RCD-001','DISCO CORPORATION','Wafer Ring Cut','Ring Cut Remover','KHA091','Wafer Ring Cut','CDP','UNIT 1','DFD6240','2025-06-01'],
        ['WSD-001','DISCO CORPORATION','Wafer sawing','Wafer Saw','NLD065','Wafer sawing','CDP','UNIT 1','DFD6362','2024-09-01'],
        ['WMN-001','NITTO DENKO CORPORATION','Wafer Mounter','Wafer Mounter','B048125','Wafer Mounter','CDP','UNIT 1','NEL MSA840VIII','2025-06-05'],
        ['DLT-001','TOTA TECHNOLOGY','DBC Loader','DBC Loader','TA2530-004','DBC Loader','FOL','UNIT 1','DMM','not avail'],
        ['','','Input loader','Input loader','TA2530-001','Input loader','FOL','UNIT 1','SLD300','not avail'],
        ['','','Conveyor','leadframe transfer','TA2527-5-031','Conveyor','FOL','UNIT 1','CV-L1','not avail'],
        ['','','Conveyor','leadframe transfer','TA2527-5-032','Conveyor','FOL','UNIT 1','CV-L1','not avail'],
        ['','','Output loader','Output Loader','TA2530-002','Output Loader','FOL','UNIT 1','SLD300','not avail'],
        ['LDT-001','TOTA TECHNOLOGY','Leadframe detach','Leadframe detach','TA2519-003','Leadframe detach','FOL','UNIT 1','PM7DM-L2','2026-01-12'],
        ['IDU-001','UNIVERSAL SYSTEM','IGBT Die Attach','IGBT Die Attach','53183301','IGBT Die Attach','FOL','UNIT 1','HSWF-REAR','2026-01-15'],
        ['SPA-001','ASM PACIFIC TECHNOLOGY','Screen print','Screen print','867319','Screen print','FOL','UNIT 1','NeoHorizon 03IX','not avail'],
        ['VRH-001','HELLER INDUSTRIES INC','Vacuum Reflow','Vacuum Reflow','0126Z5F-DCNJN-862001-03','Vacuum Reflow','FOL','UNIT 1','1912MK5-VR','not avail'],
    ];
}
function initialData(): array {
    $equipment = []; $dueDates=plannedDueDates(); $frequencies=plannedFrequencies();
    foreach (sourceRows() as $i => $row) {
        $equipment[] = ['id'=>$i+1, 'name'=>$row[0], 'code'=>$row[1], 'schedule'=>normalizePattern($row[2]), 'due_dates'=>array_fill(0,52,''), 'planned_due_date'=>$dueDates[$row[1]]??'', 'planned_frequency'=>$frequencies[$row[1]]??''];
    }
    $auxRecords=[]; foreach (auxInformationSource() as $i=>$row) $auxRecords[]=['id'=>$i+1,'values'=>normalizeAuxInformationRow($row)];
    return ['year'=>APP_YEAR, 'source_revision'=>SOURCE_REVISION, 'next_id'=>count($equipment)+1, 'equipment'=>$equipment, 'logs'=>[], 'aux_headers'=>auxInformationHeaders(), 'next_aux_id'=>count($auxRecords)+1, 'aux_information'=>$auxRecords];
}

function equipmentKey(string $name): string {
    return strtolower((string)preg_replace('/[^a-z0-9]+/i','',$name));
}

function importedPmCalendar(): array {
    // Source: PM_Calendar_Dec_2026_and_2027(1).xlsx, dated calendar sheets.
    // Each entry is ISO work week => [due date, frequency].
    return [
        2026 => [
            'WMN-001' => [49=>['2026-12-04','W'], 50=>['2026-12-11','W'], 51=>['2026-12-18','W'], 52=>['2026-12-25','H'], 53=>['2027-01-01','W']],
            'WSD-001' => [49=>['2026-12-05','W'], 50=>['2026-12-12','W'], 51=>['2026-12-19','W'], 52=>['2026-12-26','A'], 53=>['2027-01-02','W']],
            'RCD-001' => [],
            'UVL-001' => [],
            'WRD-001' => [52=>['2026-12-25','M']],
            'DBA-001' => [49=>['2026-11-30','M'], 50=>['2026-12-07','M'], 51=>['2026-12-14','W'], 52=>['2026-12-21','W'], 53=>['2026-12-28','W']],
            'DBA-002' => [49=>['2026-11-30','W'], 50=>['2026-12-07','M'], 51=>['2026-12-14','W'], 52=>['2026-12-21','W'], 53=>['2026-12-28','W']],
            'DBA-003' => [49=>['2026-12-01','W'], 50=>['2026-12-08','W'], 51=>['2026-12-15','M'], 52=>['2026-12-22','W'], 53=>['2026-12-29','W']],
            'DBA-004' => [49=>['2026-12-01','W'], 50=>['2026-12-08','W'], 51=>['2026-12-15','W'], 52=>['2026-12-22','M'], 53=>['2026-12-29','W']],
            'DBA-005' => [49=>['2026-12-01','W'], 50=>['2026-12-08','W'], 51=>['2026-12-15','W'], 52=>['2026-12-22','M'], 53=>['2026-12-29','W']],
            'ROA-001' => [49=>['2026-12-01','W'], 50=>['2026-12-08','W'], 51=>['2026-12-15','W'], 52=>['2026-12-22','M'], 53=>['2026-12-29','W']],
            'OVB-001' => [52=>['2026-12-23','M']],
            'PLV-001' => [49=>['2026-12-02','W'], 50=>['2026-12-09','W'], 51=>['2026-12-16','W'], 52=>['2026-12-23','M'], 53=>['2026-12-30','W']],
            'FCG-001' => [49=>['2026-11-30','W'], 50=>['2026-12-07','W'], 51=>['2026-12-14','W'], 52=>['2026-12-21','M'], 53=>['2026-12-28','W']],
            'WBAK-001' => [49=>['2026-12-03','W'], 50=>['2026-12-10','W'], 51=>['2026-12-17','W'], 52=>['2026-12-24','M'], 53=>['2026-12-31','W']],
            'WBK-001' => [49=>['2026-12-04','W'], 50=>['2026-12-11','W'], 51=>['2026-12-18','W'], 52=>['2026-12-25','M'], 53=>['2027-01-01','W']],
        ],
        2027 => [
            'WMN-001' => [
                1=>['2027-01-08','W'], 2=>['2027-01-15','W'], 3=>['2027-01-22','W'], 4=>['2027-01-29','M'], 5=>['2027-02-05','W'], 6=>['2027-02-12','W'], 7=>['2027-02-19','W'], 8=>['2027-02-26','M'],
                9=>['2027-03-05','W'], 10=>['2027-03-12','W'], 11=>['2027-03-19','W'], 12=>['2027-03-26','M'], 13=>['2027-04-02','W'], 14=>['2027-04-09','W'], 15=>['2027-04-16','W'], 16=>['2027-04-23','M'],
                17=>['2027-04-30','W'], 18=>['2027-05-07','W'], 19=>['2027-05-14','W'], 20=>['2027-05-21','M'], 21=>['2027-05-28','W'], 22=>['2027-06-04','W'], 23=>['2027-06-11','W'], 24=>['2027-06-18','W'],
                25=>['2027-06-25','H'], 26=>['2027-07-02','W'], 27=>['2027-07-09','W'], 28=>['2027-07-16','W'], 29=>['2027-07-23','M'], 30=>['2027-07-30','W'], 31=>['2027-08-06','W'], 32=>['2027-08-13','W'],
                33=>['2027-08-20','W'], 34=>['2027-08-27','M'], 35=>['2027-09-03','W'], 36=>['2027-09-10','W'], 37=>['2027-09-17','W'], 38=>['2027-09-24','M'], 39=>['2027-10-01','W'], 40=>['2027-10-08','W'],
                41=>['2027-10-15','W'], 42=>['2027-10-22','M'], 43=>['2027-10-29','W'], 44=>['2027-11-05','W'], 45=>['2027-11-12','W'], 46=>['2027-11-19','W'], 47=>['2027-11-26','M'], 48=>['2027-12-03','W'],
                49=>['2027-12-10','W'], 50=>['2027-12-17','W'], 51=>['2027-12-24','H'], 52=>['2027-12-31','W'],
            ],
            'WSD-001' => [
                1=>['2027-01-09','W'], 2=>['2027-01-16','W'], 3=>['2027-01-23','W'], 4=>['2027-01-30','M'], 5=>['2027-02-06','W'], 6=>['2027-02-13','W'], 7=>['2027-02-20','W'], 8=>['2027-02-27','M'],
                9=>['2027-03-06','W'], 10=>['2027-03-13','W'], 11=>['2027-03-20','W'], 12=>['2027-03-27','M'], 13=>['2027-04-03','W'], 14=>['2027-04-10','W'], 15=>['2027-04-17','W'], 16=>['2027-04-24','M'],
                17=>['2027-05-01','W'], 18=>['2027-05-08','W'], 19=>['2027-05-15','W'], 20=>['2027-05-22','M'], 21=>['2027-05-29','W'], 22=>['2027-06-05','W'], 23=>['2027-06-12','W'], 24=>['2027-06-19','W'],
                25=>['2027-06-26','H'], 26=>['2027-07-03','W'], 27=>['2027-07-10','W'], 28=>['2027-07-17','W'], 29=>['2027-07-24','M'], 30=>['2027-07-31','W'], 31=>['2027-08-07','W'], 32=>['2027-08-14','W'],
                33=>['2027-08-21','W'], 34=>['2027-08-28','M'], 35=>['2027-09-04','W'], 36=>['2027-09-11','W'], 37=>['2027-09-18','W'], 38=>['2027-09-25','M'], 39=>['2027-10-02','W'], 40=>['2027-10-09','W'],
                41=>['2027-10-16','W'], 42=>['2027-10-23','Q'], 43=>['2027-10-30','W'], 44=>['2027-11-06','W'], 45=>['2027-11-13','W'], 46=>['2027-11-20','W'], 47=>['2027-11-27','M'], 48=>['2027-12-04','W'],
                49=>['2027-12-11','W'], 50=>['2027-12-18','W'], 51=>['2027-12-25','A'], 52=>['2028-01-01','W'],
            ],
            'RCD-001' => [
                12=>['2027-03-25','Q'], 25=>['2027-06-24','H'], 38=>['2027-09-23','Q'], 51=>['2027-12-23','H'],
            ],
            'UVL-001' => [
                12=>['2027-03-25','Q'], 25=>['2027-06-24','Q'], 38=>['2027-09-23','Q'], 51=>['2027-12-23','Q'],
            ],
            'WRD-001' => [
                4=>['2027-01-29','M'], 8=>['2027-02-26','M'], 12=>['2027-03-26','Q'], 16=>['2027-04-23','M'], 20=>['2027-05-21','M'], 25=>['2027-06-25','H'], 29=>['2027-07-23','M'], 34=>['2027-08-27','M'],
                38=>['2027-09-24','Q'], 42=>['2027-10-22','M'], 47=>['2027-11-26','M'], 51=>['2027-12-24','A'],
            ],
            'DBA-001' => [
                1=>['2027-01-04','M'], 2=>['2027-01-11','W'], 3=>['2027-01-18','W'], 4=>['2027-01-25','W'], 5=>['2027-02-01','M'], 6=>['2027-02-08','W'], 7=>['2027-02-15','W'], 8=>['2027-02-22','W'],
                9=>['2027-03-01','M'], 10=>['2027-03-08','W'], 11=>['2027-03-15','W'], 12=>['2027-03-22','W'], 13=>['2027-03-29','M'], 14=>['2027-04-05','W'], 15=>['2027-04-12','W'], 16=>['2027-04-19','W'],
                17=>['2027-04-26','M'], 18=>['2027-05-03','W'], 19=>['2027-05-10','W'], 20=>['2027-05-17','W'], 21=>['2027-05-24','W'], 22=>['2027-05-31','H'], 23=>['2027-06-07','W'], 24=>['2027-06-14','W'],
                25=>['2027-06-21','W'], 26=>['2027-06-28','M'], 27=>['2027-07-05','W'], 28=>['2027-07-12','W'], 29=>['2027-07-19','W'], 30=>['2027-07-26','W'], 31=>['2027-08-02','M'], 32=>['2027-08-09','W'],
                33=>['2027-08-16','W'], 34=>['2027-08-23','W'], 35=>['2027-08-30','M'], 36=>['2027-09-06','W'], 37=>['2027-09-13','W'], 38=>['2027-09-20','W'], 39=>['2027-09-27','M'], 40=>['2027-10-04','W'],
                41=>['2027-10-11','W'], 42=>['2027-10-18','W'], 43=>['2027-10-25','W'], 44=>['2027-11-01','M'], 45=>['2027-11-08','W'], 46=>['2027-11-15','W'], 47=>['2027-11-22','W'], 48=>['2027-11-29','H'],
                49=>['2027-12-06','W'], 50=>['2027-12-13','W'], 51=>['2027-12-20','W'], 52=>['2027-12-27','W'],
            ],
            'DBA-002' => [
                1=>['2027-01-04','W'], 2=>['2027-01-11','M'], 3=>['2027-01-18','W'], 4=>['2027-01-25','W'], 5=>['2027-02-01','W'], 6=>['2027-02-08','M'], 7=>['2027-02-15','W'], 8=>['2027-02-22','W'],
                9=>['2027-03-01','W'], 10=>['2027-03-08','M'], 11=>['2027-03-15','W'], 12=>['2027-03-22','W'], 13=>['2027-03-29','W'], 14=>['2027-04-05','M'], 15=>['2027-04-12','W'], 16=>['2027-04-19','W'],
                17=>['2027-04-26','W'], 18=>['2027-05-03','M'], 19=>['2027-05-10','W'], 20=>['2027-05-17','W'], 21=>['2027-05-24','W'], 22=>['2027-05-31','W'], 23=>['2027-06-07','H'], 24=>['2027-06-14','W'],
                25=>['2027-06-21','W'], 26=>['2027-06-28','W'], 27=>['2027-07-05','M'], 28=>['2027-07-12','W'], 29=>['2027-07-19','W'], 30=>['2027-07-26','W'], 31=>['2027-08-02','W'], 32=>['2027-08-09','M'],
                33=>['2027-08-16','W'], 34=>['2027-08-23','W'], 35=>['2027-08-30','W'], 36=>['2027-09-06','M'], 37=>['2027-09-13','W'], 38=>['2027-09-20','W'], 39=>['2027-09-27','W'], 40=>['2027-10-04','M'],
                41=>['2027-10-11','W'], 42=>['2027-10-18','W'], 43=>['2027-10-25','W'], 44=>['2027-11-01','W'], 45=>['2027-11-08','M'], 46=>['2027-11-15','W'], 47=>['2027-11-22','W'], 48=>['2027-11-29','W'],
                49=>['2027-12-06','H'], 50=>['2027-12-13','W'], 51=>['2027-12-20','W'], 52=>['2027-12-27','W'],
            ],
            'DBA-003' => [
                1=>['2027-01-05','W'], 2=>['2027-01-12','W'], 3=>['2027-01-19','M'], 4=>['2027-01-26','W'], 5=>['2027-02-02','W'], 6=>['2027-02-09','W'], 7=>['2027-02-16','M'], 8=>['2027-02-23','W'],
                9=>['2027-03-02','W'], 10=>['2027-03-09','W'], 11=>['2027-03-16','M'], 12=>['2027-03-23','W'], 13=>['2027-03-30','W'], 14=>['2027-04-06','W'], 15=>['2027-04-13','M'], 16=>['2027-04-20','W'],
                17=>['2027-04-27','W'], 18=>['2027-05-04','W'], 19=>['2027-05-11','M'], 20=>['2027-05-18','W'], 21=>['2027-05-25','W'], 22=>['2027-06-01','W'], 23=>['2027-06-08','W'], 24=>['2027-06-15','H'],
                25=>['2027-06-22','W'], 26=>['2027-06-29','W'], 27=>['2027-07-06','W'], 28=>['2027-07-13','M'], 29=>['2027-07-20','W'], 30=>['2027-07-27','W'], 31=>['2027-08-03','W'], 32=>['2027-08-10','W'],
                33=>['2027-08-17','M'], 34=>['2027-08-24','W'], 35=>['2027-08-31','W'], 36=>['2027-09-07','W'], 37=>['2027-09-14','M'], 38=>['2027-09-21','W'], 39=>['2027-09-28','W'], 40=>['2027-10-05','W'],
                41=>['2027-10-12','M'], 42=>['2027-10-19','W'], 43=>['2027-10-26','W'], 44=>['2027-11-02','W'], 45=>['2027-11-09','W'], 46=>['2027-11-16','M'], 47=>['2027-11-23','W'], 48=>['2027-11-30','W'],
                49=>['2027-12-07','W'], 50=>['2027-12-14','H'], 51=>['2027-12-21','W'], 52=>['2027-12-28','W'],
            ],
            'DBA-004' => [
                1=>['2027-01-05','W'], 2=>['2027-01-12','W'], 3=>['2027-01-19','W'], 4=>['2027-01-26','M'], 5=>['2027-02-02','W'], 6=>['2027-02-09','W'], 7=>['2027-02-16','W'], 8=>['2027-02-23','M'],
                9=>['2027-03-02','W'], 10=>['2027-03-09','W'], 11=>['2027-03-16','W'], 12=>['2027-03-23','M'], 13=>['2027-03-30','W'], 14=>['2027-04-06','W'], 15=>['2027-04-13','W'], 16=>['2027-04-20','M'],
                17=>['2027-04-27','W'], 18=>['2027-05-04','W'], 19=>['2027-05-11','W'], 20=>['2027-05-18','M'], 21=>['2027-05-25','W'], 22=>['2027-06-01','W'], 23=>['2027-06-08','W'], 24=>['2027-06-15','W'],
                25=>['2027-06-22','H'], 26=>['2027-06-29','W'], 27=>['2027-07-06','W'], 28=>['2027-07-13','W'], 29=>['2027-07-20','M'], 30=>['2027-07-27','W'], 31=>['2027-08-03','W'], 32=>['2027-08-10','W'],
                33=>['2027-08-17','W'], 34=>['2027-08-24','M'], 35=>['2027-08-31','W'], 36=>['2027-09-07','W'], 37=>['2027-09-14','W'], 38=>['2027-09-21','M'], 39=>['2027-09-28','W'], 40=>['2027-10-05','W'],
                41=>['2027-10-12','W'], 42=>['2027-10-19','M'], 43=>['2027-10-26','W'], 44=>['2027-11-02','W'], 45=>['2027-11-09','W'], 46=>['2027-11-16','W'], 47=>['2027-11-23','M'], 48=>['2027-11-30','W'],
                49=>['2027-12-07','W'], 50=>['2027-12-14','W'], 51=>['2027-12-21','H'], 52=>['2027-12-28','W'],
            ],
            'DBA-005' => [
                1=>['2027-01-05','W'], 2=>['2027-01-12','W'], 3=>['2027-01-19','W'], 4=>['2027-01-26','M'], 5=>['2027-02-02','W'], 6=>['2027-02-09','W'], 7=>['2027-02-16','W'], 8=>['2027-02-23','M'],
                9=>['2027-03-02','W'], 10=>['2027-03-09','W'], 11=>['2027-03-16','W'], 12=>['2027-03-23','M'], 13=>['2027-03-30','W'], 14=>['2027-04-06','W'], 15=>['2027-04-13','W'], 16=>['2027-04-20','M'],
                17=>['2027-04-27','W'], 18=>['2027-05-04','W'], 19=>['2027-05-11','W'], 20=>['2027-05-18','M'], 21=>['2027-05-25','W'], 22=>['2027-06-01','W'], 23=>['2027-06-08','W'], 24=>['2027-06-15','W'],
                25=>['2027-06-22','H'], 26=>['2027-06-29','W'], 27=>['2027-07-06','W'], 28=>['2027-07-13','W'], 29=>['2027-07-20','M'], 30=>['2027-07-27','W'], 31=>['2027-08-03','W'], 32=>['2027-08-10','W'],
                33=>['2027-08-17','W'], 34=>['2027-08-24','M'], 35=>['2027-08-31','W'], 36=>['2027-09-07','W'], 37=>['2027-09-14','W'], 38=>['2027-09-21','M'], 39=>['2027-09-28','W'], 40=>['2027-10-05','W'],
                41=>['2027-10-12','W'], 42=>['2027-10-19','M'], 43=>['2027-10-26','W'], 44=>['2027-11-02','W'], 45=>['2027-11-09','W'], 46=>['2027-11-16','W'], 47=>['2027-11-23','M'], 48=>['2027-11-30','W'],
                49=>['2027-12-07','W'], 50=>['2027-12-14','W'], 51=>['2027-12-21','H'], 52=>['2027-12-28','W'],
            ],
            'ROA-001' => [
                1=>['2027-01-05','W'], 2=>['2027-01-12','W'], 3=>['2027-01-19','W'], 4=>['2027-01-26','M'], 5=>['2027-02-02','W'], 6=>['2027-02-09','W'], 7=>['2027-02-16','W'], 8=>['2027-02-23','M'],
                9=>['2027-03-02','W'], 10=>['2027-03-09','W'], 11=>['2027-03-16','W'], 12=>['2027-03-23','Q'], 13=>['2027-03-30','W'], 14=>['2027-04-06','W'], 15=>['2027-04-13','W'], 16=>['2027-04-20','M'],
                17=>['2027-04-27','W'], 18=>['2027-05-04','W'], 19=>['2027-05-11','W'], 20=>['2027-05-18','M'], 21=>['2027-05-25','W'], 22=>['2027-06-01','W'], 23=>['2027-06-08','W'], 24=>['2027-06-15','W'],
                25=>['2027-06-22','H'], 26=>['2027-06-29','W'], 27=>['2027-07-06','W'], 28=>['2027-07-13','W'], 29=>['2027-07-20','M'], 30=>['2027-07-27','W'], 31=>['2027-08-03','W'], 32=>['2027-08-10','W'],
                33=>['2027-08-17','W'], 34=>['2027-08-24','M'], 35=>['2027-08-31','W'], 36=>['2027-09-07','W'], 37=>['2027-09-14','W'], 38=>['2027-09-21','Q'], 39=>['2027-09-28','W'], 40=>['2027-10-05','W'],
                41=>['2027-10-12','W'], 42=>['2027-10-19','M'], 43=>['2027-10-26','W'], 44=>['2027-11-02','W'], 45=>['2027-11-09','W'], 46=>['2027-11-16','W'], 47=>['2027-11-23','M'], 48=>['2027-11-30','W'],
                49=>['2027-12-07','W'], 50=>['2027-12-14','W'], 51=>['2027-12-21','A'], 52=>['2027-12-28','W'],
            ],
            'OVB-001' => [
                4=>['2027-01-27','M'], 8=>['2027-02-24','M'], 12=>['2027-03-24','M'], 16=>['2027-04-21','M'], 20=>['2027-05-19','M'], 25=>['2027-06-23','H'], 29=>['2027-07-21','M'], 34=>['2027-08-25','M'],
                38=>['2027-09-22','M'], 42=>['2027-10-20','M'], 47=>['2027-11-24','M'], 51=>['2027-12-22','H'],
            ],
            'PLV-001' => [
                1=>['2027-01-06','W'], 2=>['2027-01-13','W'], 3=>['2027-01-20','W'], 4=>['2027-01-27','M'], 5=>['2027-02-03','W'], 6=>['2027-02-10','W'], 7=>['2027-02-17','W'], 8=>['2027-02-24','M'],
                9=>['2027-03-03','W'], 10=>['2027-03-10','W'], 11=>['2027-03-17','W'], 12=>['2027-03-24','M'], 13=>['2027-03-31','W'], 14=>['2027-04-07','W'], 15=>['2027-04-14','W'], 16=>['2027-04-21','M'],
                17=>['2027-04-28','W'], 18=>['2027-05-05','W'], 19=>['2027-05-12','W'], 20=>['2027-05-19','M'], 21=>['2027-05-26','W'], 22=>['2027-06-02','W'], 23=>['2027-06-09','W'], 24=>['2027-06-16','W'],
                25=>['2027-06-23','H'], 26=>['2027-06-30','W'], 27=>['2027-07-07','W'], 28=>['2027-07-14','W'], 29=>['2027-07-21','M'], 30=>['2027-07-28','W'], 31=>['2027-08-04','W'], 32=>['2027-08-11','W'],
                33=>['2027-08-18','W'], 34=>['2027-08-25','M'], 35=>['2027-09-01','W'], 36=>['2027-09-08','W'], 37=>['2027-09-15','W'], 38=>['2027-09-22','M'], 39=>['2027-09-29','W'], 40=>['2027-10-06','W'],
                41=>['2027-10-13','W'], 42=>['2027-10-20','M'], 43=>['2027-10-27','W'], 44=>['2027-11-03','W'], 45=>['2027-11-10','W'], 46=>['2027-11-17','W'], 47=>['2027-11-24','M'], 48=>['2027-12-01','W'],
                49=>['2027-12-08','W'], 50=>['2027-12-15','W'], 51=>['2027-12-22','H'], 52=>['2027-12-29','W'],
            ],
            'FCG-001' => [
                1=>['2027-01-04','W'], 2=>['2027-01-11','W'], 3=>['2027-01-18','W'], 4=>['2027-01-25','M'], 5=>['2027-02-01','W'], 6=>['2027-02-08','W'], 7=>['2027-02-15','W'], 8=>['2027-02-22','M'],
                9=>['2027-03-01','W'], 10=>['2027-03-08','W'], 11=>['2027-03-15','W'], 12=>['2027-03-22','Q'], 13=>['2027-03-29','W'], 14=>['2027-04-05','W'], 15=>['2027-04-12','W'], 16=>['2027-04-19','M'],
                17=>['2027-04-26','W'], 18=>['2027-05-03','W'], 19=>['2027-05-10','W'], 20=>['2027-05-17','M'], 21=>['2027-05-24','W'], 22=>['2027-05-31','W'], 23=>['2027-06-07','W'], 24=>['2027-06-14','W'],
                25=>['2027-06-21','H'], 26=>['2027-06-28','W'], 27=>['2027-07-05','W'], 28=>['2027-07-12','W'], 29=>['2027-07-19','M'], 30=>['2027-07-26','W'], 31=>['2027-08-02','W'], 32=>['2027-08-09','W'],
                33=>['2027-08-16','W'], 34=>['2027-08-23','M'], 35=>['2027-08-30','W'], 36=>['2027-09-06','W'], 37=>['2027-09-13','W'], 38=>['2027-09-20','Q'], 39=>['2027-09-27','W'], 40=>['2027-10-04','W'],
                41=>['2027-10-11','W'], 42=>['2027-10-18','M'], 43=>['2027-10-25','W'], 44=>['2027-11-01','W'], 45=>['2027-11-08','W'], 46=>['2027-11-15','W'], 47=>['2027-11-22','M'], 48=>['2027-11-29','W'],
                49=>['2027-12-06','W'], 50=>['2027-12-13','W'], 51=>['2027-12-20','A'], 52=>['2027-12-27','W'],
            ],
            'WBAK-001' => [
                1=>['2027-01-07','W'], 2=>['2027-01-14','W'], 3=>['2027-01-21','W'], 4=>['2027-01-28','M'], 5=>['2027-02-04','W'], 6=>['2027-02-11','W'], 7=>['2027-02-18','W'], 8=>['2027-02-25','M'],
                9=>['2027-03-04','W'], 10=>['2027-03-11','W'], 11=>['2027-03-18','W'], 12=>['2027-03-25','Q'], 13=>['2027-04-01','W'], 14=>['2027-04-08','W'], 15=>['2027-04-15','W'], 16=>['2027-04-22','M'],
                17=>['2027-04-29','W'], 18=>['2027-05-06','W'], 19=>['2027-05-13','W'], 20=>['2027-05-20','M'], 21=>['2027-05-27','W'], 22=>['2027-06-03','W'], 23=>['2027-06-10','W'], 24=>['2027-06-17','W'],
                25=>['2027-06-24','H'], 26=>['2027-07-01','W'], 27=>['2027-07-08','W'], 28=>['2027-07-15','W'], 29=>['2027-07-22','M'], 30=>['2027-07-29','W'], 31=>['2027-08-05','W'], 32=>['2027-08-12','W'],
                33=>['2027-08-19','W'], 34=>['2027-08-26','M'], 35=>['2027-09-02','W'], 36=>['2027-09-09','W'], 37=>['2027-09-16','W'], 38=>['2027-09-23','Q'], 39=>['2027-09-30','W'], 40=>['2027-10-07','W'],
                41=>['2027-10-14','W'], 42=>['2027-10-21','M'], 43=>['2027-10-28','W'], 44=>['2027-11-04','W'], 45=>['2027-11-11','W'], 46=>['2027-11-18','W'], 47=>['2027-11-25','M'], 48=>['2027-12-02','W'],
                49=>['2027-12-09','W'], 50=>['2027-12-16','W'], 51=>['2027-12-23','A'], 52=>['2027-12-30','W'],
            ],
            'WBK-001' => [
                1=>['2027-01-08','W'], 2=>['2027-01-15','W'], 3=>['2027-01-22','W'], 4=>['2027-01-29','M'], 5=>['2027-02-05','W'], 6=>['2027-02-12','W'], 7=>['2027-02-19','W'], 8=>['2027-02-26','M'],
                9=>['2027-03-05','W'], 10=>['2027-03-12','W'], 11=>['2027-03-19','W'], 12=>['2027-03-26','Q'], 13=>['2027-04-02','W'], 14=>['2027-04-09','W'], 15=>['2027-04-16','W'], 16=>['2027-04-23','M'],
                17=>['2027-04-30','W'], 18=>['2027-05-07','W'], 19=>['2027-05-14','W'], 20=>['2027-05-21','M'], 21=>['2027-05-28','W'], 22=>['2027-06-04','W'], 23=>['2027-06-11','W'], 24=>['2027-06-18','W'],
                25=>['2027-06-25','H'], 26=>['2027-07-02','W'], 27=>['2027-07-09','W'], 28=>['2027-07-16','W'], 29=>['2027-07-23','M'], 30=>['2027-07-30','W'], 31=>['2027-08-06','W'], 32=>['2027-08-13','W'],
                33=>['2027-08-20','W'], 34=>['2027-08-27','M'], 35=>['2027-09-03','W'], 36=>['2027-09-10','W'], 37=>['2027-09-17','W'], 38=>['2027-09-24','Q'], 39=>['2027-10-01','W'], 40=>['2027-10-08','W'],
                41=>['2027-10-15','W'], 42=>['2027-10-22','M'], 43=>['2027-10-29','W'], 44=>['2027-11-05','W'], 45=>['2027-11-12','W'], 46=>['2027-11-19','W'], 47=>['2027-11-26','M'], 48=>['2027-12-03','W'],
                49=>['2027-12-10','W'], 50=>['2027-12-17','W'], 51=>['2027-12-24','A'], 52=>['2027-12-31','W'],
            ],
        ],
    ];
}

function calendarWeekCount(int $year): int {
    return (int)(new DateTimeImmutable($year.'-12-28'))->format('W');
}

function calendarEquipment(array $equipment, int $year): array {
    $weeks = calendarWeekCount($year);
    if ($year === APP_YEAR) {
        $equipment['schedule'] = array_pad($equipment['schedule'] ?? [], $weeks, '');
        $equipment['due_dates'] = array_pad($equipment['due_dates'] ?? [], $weeks, '');
        return $equipment;
    }
    $plan = $equipment['calendar_by_year'][$year] ?? [];
    $plan['schedule'] = array_pad($plan['schedule'] ?? [], $weeks, '');
    $plan['due_dates'] = array_pad($plan['due_dates'] ?? [], $weeks, '');
    $plan['schedule_mode'] = 'enrollment_combined';
    $plan += ['enrolled_on'=>'','planned_due_date'=>'','planned_frequency'=>'','planned_frequencies'=>[],'start_week'=>1];
    return array_replace($equipment, $plan);
}

function importPmCalendar(array &$data): void {
    $alreadyImported = ($data['imported_calendar_revision'] ?? '') === IMPORTED_CALENDAR_REVISION;
    $needsDecemberFix = empty($data['imported_2026_combined_frequencies']);
    $needs2027Fix = empty($data['imported_2027_combined_frequencies']);
    if ($alreadyImported && !$needsDecemberFix && !$needs2027Fix) return;
    $decemberCombinedWeeks = [
        'WMN-001' => [52],
        'WSD-001' => [52],
        'DBA-001' => [49, 50],
        'DBA-002' => [50],
        'DBA-003' => [51],
        'DBA-004' => [52],
        'DBA-005' => [52],
        'ROA-001' => [52],
        'PLV-001' => [52],
        'FCG-001' => [52],
        'WBAK-001' => [52],
        'WBK-001' => [52],
    ];
    $combinedWeeks = [
        'WMN-001' => [4, 8, 12, 16, 20, 25, 29, 34, 38, 42, 47, 51],
        'WSD-001' => [4, 8, 12, 16, 20, 25, 29, 34, 38, 42, 47, 51],
        'DBA-001' => [1, 5, 9, 13, 17, 22, 26, 31, 35, 39, 44, 48],
        'DBA-002' => [2, 6, 10, 14, 18, 23, 27, 32, 36, 40, 45, 49],
        'DBA-003' => [3, 7, 11, 15, 19, 24, 28, 33, 37, 41, 46, 50],
        'DBA-004' => [4, 8, 12, 16, 20, 25, 29, 34, 38, 42, 47, 51],
        'DBA-005' => [4, 8, 12, 16, 20, 25, 29, 34, 38, 42, 47, 51],
        'ROA-001' => [4, 8, 12, 16, 20, 25, 29, 34, 38, 42, 47, 51],
        'PLV-001' => [4, 8, 12, 16, 20, 25, 29, 34, 38, 42, 47, 51],
        'FCG-001' => [4, 8, 12, 16, 20, 25, 29, 34, 38, 42, 47, 51],
        'WBAK-001' => [4, 8, 12, 16, 20, 25, 29, 34, 38, 42, 47, 51],
        'WBK-001' => [4, 8, 12, 16, 20, 25, 29, 34, 38, 42, 47, 51],
    ];
    $source = importedPmCalendar();
    foreach ($data['equipment'] as &$equipment) {
        $code = normalizedMachineId($equipment['code']);
        if (!array_key_exists($code, $source[2026])) continue;
        if ($alreadyImported) {
            if ($needsDecemberFix) {
                foreach ($decemberCombinedWeeks[$code] ?? [] as $week) {
                    if (!empty($equipment['schedule'][$week-1]) || !empty($equipment['due_dates'][$week-1])) continue;
                    [$equipment['due_dates'][$week-1], $equipment['schedule'][$week-1]] = $source[2026][$code][$week];
                }
            }
            if (!$needs2027Fix || empty($combinedWeeks[$code])) continue;
            $plan = calendarEquipment($equipment, 2027);
            foreach ($combinedWeeks[$code] as $week) {
                if ($plan['schedule'][$week-1] !== '' || $plan['due_dates'][$week-1] !== '') continue;
                [$plan['due_dates'][$week-1], $plan['schedule'][$week-1]] = $source[2027][$code][$week];
            }
            $plan['planned_frequencies'] = array_values(array_unique(array_merge(
                $plan['planned_frequencies'], array_filter($plan['schedule'])
            )));
            $savedPlan = $equipment['calendar_by_year'][2027] ?? [];
            foreach (['schedule', 'due_dates', 'planned_frequencies'] as $field) {
                $savedPlan[$field] = $plan[$field];
            }
            $equipment['calendar_by_year'][2027] = $savedPlan;
            continue;
        }
        for ($week=49; $week<=calendarWeekCount(2026); $week++) {
            [$date, $frequency] = $source[2026][$code][$week] ?? ['', ''];
            $equipment['schedule'][$week-1] = $frequency;
            $equipment['due_dates'][$week-1] = $date;
        }
        $equipment['explicit_calendar_from_week'] = 49;
        $plan = ['schedule'=>array_fill(0,calendarWeekCount(2027),''),'due_dates'=>array_fill(0,calendarWeekCount(2027),'')];
        foreach ($source[2027][$code] as $week => [$date, $frequency]) {
            $plan['schedule'][$week-1] = $frequency;
            $plan['due_dates'][$week-1] = $date;
        }
        $plan['planned_frequencies'] = array_values(array_unique(array_filter($plan['schedule'])));
        $plan['planned_due_date'] = reset($source[2027][$code])[0] ?? '';
        $plan['start_week'] = array_key_first($source[2027][$code]) ?? 1;
        $equipment['calendar_by_year'][2027] = $plan;
    }
    unset($equipment);
    $data['imported_calendar_revision'] = IMPORTED_CALENDAR_REVISION;
    $data['imported_2026_combined_frequencies'] = true;
    $data['imported_2027_combined_frequencies'] = true;
    saveData($data);
}

function besiChecklistItems(): array {
    // DB2100_HSI_PM_Checklist_All_Frequencies.xlsx, Rev. 0.
    return [
        ['General - Safety covers and warning decals — Condition: Covers securely fastened; decals present and undamaged', 'S'],
        ['Substrate Handler - Strip handler process support — Condition: Clean; no residue; do not touch die sensor with ethanol', 'S'],
        ['Substrate Handler - Strip handler clamps — Condition: Clean and free of epoxy/residue', 'S'],
        ['Substrate Handler - Down-holder rails — Condition: Lower surfaces clean; rails correctly reinstalled', 'S'],
        ['Substrate Handler - Roll-out upper and lower rollers — Condition: Clean and freely rotating', 'S'],
        ['Substrate Handler - Strip Marking Unit stamps — Condition: Stamps clean; holder and pneumatic hoses correctly reinstalled', 'S'],
        ['Dispenser - Epoxy dispenser nozzle/capillary — Condition: Flushed and clean; capillary correctly reinstalled', 'S'],
        ['Dispenser - Epoxy dispenser rocker and holder — Condition: Clean and correctly reinstalled', 'S'],
        ['Dual Dispenser - Dual dispenser nozzles/capillaries — Condition: Flushed and clean; capillaries correctly reinstalled', 'S'],
        ['Dual Dispenser - Dual dispenser rocker — Condition: Clean and correctly reinstalled', 'S'],
        ['Finalization - Initialize machine after maintenance — Condition: Emergency stop released; machine initialized without error', 'S'],
        ['Substrate Handler - Magazine Handler X rod push-in cleaning and lubrication — Condition: Rod clean; correct lubricant applied; smooth movement', 'H'],
        ['Pick & Place - Z axis cleaning and lubrication — Condition: Axis clean; correct lubricant applied; smooth movement', 'H'],
        ['Pick & Place - Bond head cleaning and check - HFBH 3.2 — Condition: Bond head clean; checks completed; no damage or abnormality', 'H'],
        ['Pick & Place - Bond head cleaning and check - HPBH 2.0 — Condition: Bond head clean; checks completed; no damage or abnormality', 'H'],
        ['Pick & Place - Die sensor cleaning — Condition: Sensor clean and undamaged; sensing function normal', 'H'],
        ['Pick & Place - Liquid Cooling System coolant level — Condition: Coolant level within specified range; no leakage', 'H'],
        ['Die Carrier - Die ejector needle actuator lubrication — Condition: Correct lubricant applied; actuator moves smoothly', 'H'],
        ['Base - Ionizer check — Condition: Ionizer clean and operating normally', 'H'],
        ['Vision - DVI vision camera lens — Condition: Lens clean; image clear', 'H'],
        ['Vision - PVI vision camera lens — Condition: Lens clean; image clear', 'H'],
        ['Vision - BVI vision camera lens — Condition: Lens clean; image clear', 'H'],
        ['Vision - UVI vision camera lens — Condition: Lens clean; image clear', 'H'],
        ['Substrate Handler - Top Stack Loader cleaning and lubrication — Condition: Clean; correct lubrication; smooth movement', 'A'],
        ['Substrate Handler - Magazine Handler cleaning and lubrication — Condition: Clean; correct lubrication; smooth movement', 'A'],
        ['Substrate Handler - Strip Handler X guide rail cleaning and lubrication — Condition: Guide rail clean and lubricated; smooth movement', 'A'],
        ['Substrate Handler - Strip Handler roll-out cleaning and lubrication — Condition: Roll-out clean and lubricated; smooth movement', 'A'],
        ['Pick & Place - XMM cleaning and lubrication — Condition: Lead screw/guide surfaces clean and lubricated', 'A'],
        ['Pick & Place - Y axis linear guide lubrication — Condition: Correct lubricant applied; smooth movement', 'A'],
        ['Pick & Place - Phi axis drive belt check and adjustment — Condition: Belt undamaged and tension within specification', 'A'],
        ['Pick & Place - Bond Vision shuttle cleaning — Condition: Shuttle clean; smooth travel', 'A'],
        ['Pick & Place - Bond Vision shuttle belt tension adjustment — Condition: Belt undamaged and tension within specification', 'A'],
        ['Pick & Place - Bond head removal — Condition: Bond head safely removed per procedure; connectors/components protected', 'A'],
        ['Pick & Place - HFBH 3.2 bond head cleaning — Condition: Bond head components clean and undamaged', 'A'],
        ['Pick & Place - HFBH 3.2 bond head sealing replacement — Condition: New pneumatic sealing installed; no leakage', 'A'],
        ['Pick & Place - HPBH 2.0 bond head ESD brush check — Condition: Brush condition acceptable; replace if worn/damaged', 'A'],
        ['Pick & Place - HPBH 2.0 bond head lubrication — Condition: Correct lubricant applied to specified points', 'A'],
        ['Pick & Place - HPBH 2.0 bond head cleaning — Condition: Bond head components clean and undamaged', 'A'],
        ['Pick & Place - Bond head installation — Condition: Bond head correctly installed and secured', 'A'],
        ['Pick & Place - Bond head vacuum valve replacement — Condition: New valve installed; vacuum function normal', 'A'],
        ['Pick & Place - Bond head vacuum filter check — Condition: Filter clean/serviceable; replace if required', 'A'],
        ['Pick & Place - Liquid Cooling System insulation check — Condition: Insulation intact; no condensation or leakage', 'A'],
        ['Pick & Place - BHMS cleaning and lubrication — Condition: BHMS clean and lubricated; movement/measurement normal', 'A'],
        ['Die Carrier - Die ejector cleaning and lubrication — Condition: Assembly clean and lubricated; smooth movement', 'A'],
        ['Die Carrier - Wafer table drive belt check and adjustment — Condition: Belt undamaged and tension within specification', 'A'],
        ['Die Carrier - Wafer table cleaning and lubrication — Condition: Table/guide clean and lubricated; smooth movement', 'A'],
        ['Die Carrier - Expansion Unit cleaning and lubrication — Condition: Unit clean and lubricated; smooth movement', 'A'],
        ['Die Carrier - Expansion Unit check and adjustment — Condition: Operation and adjustment within specification', 'A'],
        ['Die Carrier - Wafer gripper cleaning and lubrication — Condition: Gripper clean and lubricated; movement normal', 'A'],
        ['Die Carrier - Wafer gripper drive belt check and adjustment — Condition: Belt undamaged and tension within specification', 'A'],
        ['Die Carrier - Cassette lift drive belt check and adjustment — Condition: Belt undamaged and tension within specification', 'A'],
        ['Die Carrier - Cassette lift Z axis cleaning and lubrication — Condition: Axis clean and lubricated; smooth movement', 'A'],
        ['Die Carrier - Cassette lift shock absorber check — Condition: Shock absorber functional; replace if defective', 'A'],
        ['Dispenser - Dispenser cleaning and lubrication — Condition: Dispenser clean and lubricated; motion normal', 'A'],
        ['Dispenser - Z axis drive belt check and adjustment — Condition: Belt undamaged and tension within specification', 'A'],
        ['Dual Dispenser - Preparation for yearly maintenance — Condition: Dual dispenser safely prepared per procedure', 'A'],
        ['Dual Dispenser - Dual dispenser cleaning and lubrication — Condition: Assembly clean and lubricated; motion normal', 'A'],
        ['Dual Dispenser - Dual dispenser drive belts cleaning and check — Condition: Belts clean, undamaged and correctly tensioned', 'A'],
        ['Base - Base overall cleaning — Condition: Machine base and internal areas clean', 'A'],
        ['Base - Filter pad cleaning — Condition: Filter pad clean and correctly reinstalled', 'A'],
        ['Base - Air Maintenance Unit filter replacement — Condition: New air and sub-micro filters installed; no leakage', 'A'],
        ['Base - Clean Kit filter replacement — Condition: New filter installed correctly', 'A'],
        ['Finalization - Mount covers — Condition: All covers installed and securely fastened', 'A'],
        ['Finalization - Initialize and run in axes — Condition: All axes initialized/run-in without error', 'A'],
        ['Finalization - Calibration — Condition: Required calibrations completed and results within specification', 'A'],
        ['Dual Dispenser - Finalize yearly maintenance — Condition: Dual dispenser reassembled and operational', 'A'],
    ];
}

function importBesiPm2027(array &$data, bool $includeQuarterly = false): void {
    $importFlag = $includeQuarterly ? 'besi_pm_2027_quarterly_imported' : 'besi_pm_2027_imported';
    if (!empty($data[$importFlag])) return;
    if ($includeQuarterly && empty($data['besi_pm_2027_imported'])) return;

    $model = 'ESEC2100hsi';
    if (!findChecklistTemplateByModel($data, $model)) {
        $items = [];
        foreach (besiChecklistItems() as [$item, $level]) {
            $items[] = ['id'=>$data['next_checklist_item_id']++, 'check_item'=>$item, 'frequencies'=>[$level]];
        }
        $data['checklist_templates'][] = [
            'id'=>$data['next_checklist_template_id']++, 'model_number'=>$model, 'items'=>$items,
        ];
    }

    $year = 2027;
    $weeks = calendarWeekCount($year);
    $machineIndexes = [];
    $dailyLoad = [];
    foreach ($data['equipment'] as $index => $machine) {
        $code = normalizedMachineId($machine['code']);
        $machineIndexes[$code] = $index;
        foreach ([APP_YEAR, $year] as $calendarYear) {
            $plan = calendarEquipment($machine, $calendarYear);
            for ($week = 1; $week <= calendarWeekCount($calendarYear); $week++) {
                [$frequency, $date] = pmScheduleOccurrence($plan, $calendarYear, $week);
                if ($frequency === '' || !str_starts_with($date, '2027-')) continue;
                $date = advanceToPreviousScheduleDay(new DateTimeImmutable($date))->format('Y-m-d');
                $dailyLoad[$date] = ($dailyLoad[$date] ?? 0) + 1;
            }
        }
    }

    foreach (['DBB-001'=>3, 'DBB-002'=>4] as $code => $preferredDay) {
        $index = $machineIndexes[$code] ?? null;
        $machine = $index === null ? [] : $data['equipment'][$index];
        $plan = $machine['calendar_by_year'][$year] ?? [];
        if (!$includeQuarterly && (array_filter($plan['schedule'] ?? []) || array_filter($plan['due_dates'] ?? []))) continue;
        $plan['schedule'] = array_pad($plan['schedule'] ?? [], $weeks, '');
        $plan['due_dates'] = array_pad($plan['due_dates'] ?? [], $weeks, '');
        $targets = $includeQuarterly ? [13=>'Q', 39=>'Q'] : [26=>'H', 52=>'A'];
        foreach ($targets as $targetWeek => $frequency) {
            if ($includeQuarterly && in_array('Q', array_slice($plan['schedule'], $targetWeek-3, 3), true)) continue;
            $scheduled = false;
            foreach ([$targetWeek, $targetWeek - 1, $targetWeek - 2] as $week) {
                if ($plan['schedule'][$week-1] !== '' || $plan['due_dates'][$week-1] !== '') continue;
                $weekStart = (new DateTimeImmutable())->setISODate($year, $week);
                foreach (array_unique([$preferredDay, 3, 4, 5, 6, 1, 2]) as $day) {
                    $date = $weekStart->modify('+'.($day - 1).' days')->format('Y-m-d');
                    if (($dailyLoad[$date] ?? 0) >= 3) continue;
                    $dailyLoad[$date] = ($dailyLoad[$date] ?? 0) + 1;
                    $plan['schedule'][$week-1] = $frequency;
                    $plan['due_dates'][$week-1] = $date;
                    $scheduled = true;
                    break 2;
                }
            }
            if (!$scheduled) {
                // Keep existing PM dates intact if the live calendar has no room.
                error_log('BESI 2027 PM import: no available '.$frequency.' slot for '.$code);
                saveData($data);
                return;
            }
        }
        $plan['planned_frequencies'] = array_values(array_unique(array_filter($plan['schedule'])));
        if (!$includeQuarterly) {
            $plan['planned_frequency'] = 'H';
            $plan['planned_due_date'] = current(array_filter($plan['due_dates']));
            $plan['enrolled_on'] = $plan['planned_due_date'];
            $plan['start_week'] = array_key_first(array_filter($plan['schedule'])) + 1;
        }
        if ($index === null) {
            $data['equipment'][] = ['id'=>$data['next_id']++, 'name'=>'BESI ESEC 2100 HSI Die Bonder', 'code'=>$code, 'schedule'=>[], 'due_dates'=>[]];
            $index = array_key_last($data['equipment']);
        }
        $data['equipment'][$index]['calendar_by_year'][$year] = $plan;
    }
    $data[$importFlag] = true;
    saveData($data);
}

function integratedLineChecklists2027(): array {
    return [
        'DLT-001' => ['model'=>'DMM', 'name'=>'TOTA DBC Loader', 'items'=>[
            ['DBC Loader magazine — Clean unloading/feeding area
Remove dust, particles, debris, and foreign material from the unloading path, guides, supports, pushers/grippers, and accessible surfaces. Keep the path clear.', ['Q']],
            ['DBC Loader magazine — Check material guides and supports
Verify guides, stops, rails, supports, and contact surfaces are secure and correctly positioned. Check for damage, burrs, contamination, looseness, or misalignment.', ['Q']],
            ['DBC Loader magazine — Check CDA pressure and leakage
Verify CDA supply is within 60–80 PSI. Inspect tubing, fittings, cylinders, and valves for leakage, damage, or abnormal movement.', ['Q']],
            ['DBC Loader magazine — Functional and safety check
Run a controlled unload cycle. Verify sensors, material detection, actuator movement, start/stop, emergency stop, and interlocks. Confirm smooth operation without abnormal noise, jams, or alarms.', ['Q']],
            ['DBC Loader magazine — Inspect electrical wiring and connections
Apply LOTO. Inspect accessible terminals, connectors, wiring, grounding, and control components for looseness, heat marks, corrosion, or damage. Tighten to applicable specification.', ['Q']],
            ['DBC Loader magazine — Inspect drive/actuator and mechanical components
Check motors/actuators, shafts, bearings, slides, gears, belts/couplings if fitted, brackets, and fasteners for wear, looseness, abnormal vibration, or noise.', ['Q']],
            ['DBC Loader magazine — Inspect unloading mechanism and alignment
Check lift/transfer/unloading mechanism, guide rails, stops, supports, clamps, and adjustment points. Verify alignment and secure mounting; correct excessive play or interference.', ['Q']],
            ['DBC Loader magazine — Inspect pusher/gripper/transfer components
Check pushers, grippers, rollers, cylinders, linkages, and contact surfaces for wear, contamination, looseness, and smooth repeatable movement.', ['Q']],
            ['DBC Loader magazine — Inspect pneumatic FRL/regulator and valves
Check filter/regulator, solenoid valves, tubing, fittings, cylinders, and air leaks. Verify pressure remains within 60–80 PSI and correct defects.', ['Q']],
            ['DBC Loader magazine — Inspect sensors and brackets
Clean sensor faces and verify mounting/alignment. Check material presence/position sensors, limit/proximity/photo sensors, connectors, and brackets for looseness or damage.', ['Q']],
            ['DBC Loader magazine — Check lubrication points
Inspect manufacturer-specified lubrication points such as bearings, guides, slides, pivots, and moving mechanisms. Clean before lubrication and use only the specified lubricant.', ['Q']],
            ['DBC Loader magazine — Full operational verification
Run multiple normal cycles. Verify unloading/transfer accuracy, sensor response, pneumatic action, sequence, alarms, interlocks, and emergency stop. Record abnormalities.', ['Q']],
            ['DBC Loader magazine — Comprehensive electrical inspection
Perform LOTO. Inspect wiring, terminals, grounding, motor/actuator connections, protection devices, sensors, and control components. Qualified personnel should perform applicable electrical tests per site/OEM requirements.', ['A']],
            ['DBC Loader magazine — Comprehensive mechanical and pneumatic inspection
Inspect and, where necessary, replace worn guides, bearings, slides, pushers, grippers, cylinders, seals, tubing, fittings, fasteners, and drive components. Renew lubrication per OEM requirements and correct air leaks.', ['A']],
            ['DBC Loader magazine — Safety and performance validation
Verify emergency stop, guards/interlocks, sensors, material detection, unloading sequence, alarms, start/stop controls, and complete automatic/manual operation. Record findings and corrective actions.', ['A']],
            ['DBC Loader — Clean DCB mounting/work area
Remove dust, particles, debris, and foreign material from the mounting area, fixtures, guides, clamps, work surface, sensors, and accessible machine surfaces. Keep the work path clear.', ['Q']],
            ['DBC Loader — Inspect mounting fixture and guides
Check fixture, guide rails, stops, supports, clamps, and contact surfaces for looseness, damage, contamination, burrs, or misalignment. Confirm smooth movement.', ['Q']],
            ['DBC Loader — Check CDA pressure and leakage
Verify CDA supply is within 60–80 PSI. Inspect pneumatic tubing, fittings, cylinders, and valves for visible/audible leakage, damage, or abnormal movement.', ['Q']],
            ['DBC Loader — Functional and safety check
Run a controlled machine cycle. Verify material detection, sensor response, actuator/mounting sequence, start/stop, emergency stop, and interlocks. Confirm smooth operation without abnormal noise, jams, or alarms.', ['Q']],
            ['DBC Loader — Inspect electrical wiring and connections
Apply LOTO. Inspect accessible terminals, connectors, wiring, grounding, and control components for looseness, heat marks, corrosion, or damage. Tighten to applicable specification.', ['Q']],
            ['DBC Loader — Inspect drive and actuator components
Check motors/actuators, shafts, bearings, slides, gears, belts/couplings if fitted, brackets, and fasteners for wear, looseness, abnormal vibration, or noise.', ['Q']],
            ['DBC Loader — Inspect mounting mechanism alignment
Check mounting head/fixture, guide rails, stops, supports, clamps, and adjustment points. Verify alignment, secure mounting, and correct clearances; correct interference or excessive play.', ['Q']],
            ['DBC Loader — Inspect clamps/grippers and transfer mechanism
Check clamps, grippers, pushers, cylinders, linkages, rollers, and contact surfaces for wear, contamination, looseness, and smooth repeatable movement.', ['Q']],
            ['DBC Loader — Inspect pneumatic FRL/regulator and valves
Check filter/regulator, solenoid valves, tubing, fittings, cylinders, and air leaks. Verify pressure remains within 60–80 PSI and correct defects.', ['Q']],
            ['DBC Loader — Inspect sensors and sensor brackets
Clean sensor faces and verify mounting/alignment. Check presence/position, limit/proximity/photo sensors, connectors, and brackets for contamination, looseness, or damage.', ['Q']],
            ['DBC Loader — Check lubrication points
Inspect manufacturer-specified lubrication points such as bearings, slides, guides, pivots, and moving mechanisms. Clean before lubrication and use only the specified lubricant.', ['Q']],
            ['DBC Loader — Full operational verification
Run multiple normal machine cycles. Verify mounting accuracy/repeatability, sensor response, actuator sequence, pneumatic action, alarms, interlocks, and emergency stop. Record abnormalities.', ['Q']],
            ['DBC Loader — Comprehensive electrical inspection
Perform LOTO. Inspect wiring, terminals, grounding, actuator/motor connections, protection devices, sensors, and control components. Qualified personnel should perform applicable electrical tests per site/OEM requirements.', ['A']],
            ['DBC Loader — Comprehensive mechanical and pneumatic inspection
Inspect and, where necessary, replace worn guides, bearings, slides, clamps, grippers, cylinders, seals, tubing, fittings, fasteners, and drive components. Renew lubrication per OEM requirements and correct air leaks.', ['A']],
            ['DBC Loader — Safety and performance validation
Verify emergency stop, guards/interlocks, sensors, material detection, mounting sequence, alarms, start/stop controls, and complete automatic/manual operation. Record findings, corrective actions, and baseline condition.', ['A']],
            ['DBC Loader — Clean machine exterior, work area and accessible surfaces; remove dust, debris and material residue.
No excessive contamination; work area clear. Tool or method: Lint-free cloth / vacuum', ['Q']],
            ['DBC Loader — Inspect visible cables, connectors, hoses and pneumatic fittings for damage, looseness or leakage.
No cuts, exposed conductors, loose connectors or air leaks. Tool or method: Visual inspection / leak check', ['Q']],
            ['DBC Loader — Inspect moving/guide mechanisms and fixture area; remove debris and check for abnormal looseness or noise.
Movement is smooth; no abnormal play, noise or obstruction. Tool or method: Visual / manual check', ['Q']],
            ['DBC Loader — Check emergency-stop buttons, door/guard interlocks and other accessible safety devices.
Safety devices operate correctly; machine stops when required. Tool or method: Functional test', ['Q']],
            ['DBC Loader — Check HMI/control panel for alarms, abnormal indicators and error history; record recurring alarms.
No unresolved alarm; recurring faults escalated to maintenance/engineering. Tool or method: HMI inspection / maintenance log', ['Q']],
            ['DBC Loader — Inspect and clean pneumatic FRL/regulator area; verify air pressure and drain moisture if applicable.
Supply remains within machine requirement: 60–80 PSI; no excessive moisture/contamination. Tool or method: Pressure gauge / visual', ['Q']],
            ['DBC Loader — Inspect pneumatic cylinders, valves, tubing and fittings for leakage, wear and secure mounting.
No significant leakage; components securely mounted. Tool or method: Visual / leak check', ['Q']],
            ['DBC Loader — Clean and inspect linear guides, slides, rails and moving mechanisms; lubricate only where specified by OEM.
Smooth movement; lubricant present where required; no contamination buildup. Tool or method: Approved lubricant / cloth', ['Q']],
            ['DBC Loader — Inspect fixture, clamps, tooling and mounting hardware; check alignment and fastener tightness.
No looseness, damage or visible misalignment. Tool or method: Visual / torque tool as applicable', ['Q']],
            ['DBC Loader — Inspect sensors, photoelectric/proximity devices and sensor brackets; clean sensing surfaces.
Sensors clean, secure and consistently detect target. Tool or method: Lint-free cloth / functional test', ['Q']],
            ['DBC Loader — Inspect electrical cabinet, terminal blocks, connectors, cooling/filter areas and visible wiring for heat, dust or looseness.
No abnormal heat marks, dust accumulation, loose terminals or damaged wiring. Tool or method: Visual; qualified electrical inspection', ['Q']],
            ['DBC Loader — Verify machine operating functions through a controlled dry cycle; observe motion, positioning and abnormal vibration/noise.
Cycle completes normally; no abnormal vibration/noise or positioning issue. Tool or method: Test run / HMI', ['Q']],
            ['DBC Loader — Review PM history and breakdown/alarm records; identify repeat failures and corrective actions.
Recurring issues documented and corrective action assigned where needed. Tool or method: PM/breakdown records', ['Q']],
            ['DBC Loader — Perform comprehensive mechanical inspection: guides, slides, drive/motion components, fixtures, fasteners and structural parts; check wear and alignment.
No unacceptable wear, looseness, cracking or misalignment; replace worn parts as required. Tool or method: Visual, measurement tools, torque tools', ['A']],
            ['DBC Loader — Perform comprehensive electrical and safety inspection: power connections, grounding, cabinet condition, E-stop/interlocks and machine safety functions.
Connections and grounding satisfactory; safety functions verified; defects corrected before release. Tool or method: Qualified electrical test / functional test', ['A']],
            ['DBC Loader — Perform complete machine functional validation after PM: pneumatic pressure, motion, sensors, HMI, alarms, safety devices and representative dry-run/production trial.
Machine operates reliably and meets normal operating condition; PM record and open actions completed. Tool or method: Full functional test / checklist', ['A']],
        ]],
        'IDU-001' => ['model'=>'HSWF-REAR', 'name'=>'Universal IGBT Die Attach', 'items'=>[
            ['PLV-001 — INDICATOR LIGHT Check the status of the indicator light of the machine if it is damaged and replace it in time.', ['Q']],
            ['PLV-001 — INNER CHAMBER CLEANING Use standard PM program cleaning the inner chamber.', ['Q']],
            ['PLV-001 — Ejector rod Check whether the ejector rod is deformed. If there is deformation ,it should be replaced in time.', ['Q']],
            ['PLV-001 — CHAMBER LEAK  Confirm the exhaust if there is an oil leak,finding oil spill stopped and repaired in time.Loosen the relief screw,drain off the waste oil in the pump,then screw on and lock the screw(only for oil pump).', ['Q']],
            ['PLV-001 — Feed belt Check the condition of the feed belt.(only for VSP-88D- Pro1)', ['Q']],
            ['PLV-001 — GASKET Check seal tightness,replace if damaged or defective seal.', ['H']],
            ['PLV-001 — VACUUM PUMP Drain the residual oil in the pump,inject new oil to the lower limit of the oil level,run the procedure to clean the impurities in the pump,repeat 2 or 3 times until the discharged oil color is normal color,and inject the oil to the oil mark two-thirds.', ['H']],
            ['PLV-001 — FILTER CHECK Cheak if the filter at the inlet is contaminated and replace.', ['H']],
            ['PLV-001 — Cavity orbit Check track wall condition(only for VSP-88D-Pro1) Track inner wall smoothing.', ['H']],
            ['PLV-001 — Drive belt drive shaft\\ gear. Check the transmission shaft and gear condition.(only for VSP-88D-Pro1)transmission shaft and gear are not damaged.', ['H']],
            ['PLV-001 — ESD Resistance Direction 1.Check that the resistance from rail to loader is less than 10 Ohm.(VSP-88H excepted)2.    Check that the resistance from rail to UNLOADER is less than 10 Ohm.(VSP-88H excepted)3.    Check the resistance between unloader and loader and should be less than 10 Ohm.(VSP-88H excepted)4. Check the resistance between ground and chamber door lock latch and should be less than 10 Ohm.', ['H']],
            ['QES PWB2100V — Shutdown and safety: Isolate the machine
Press EMO and OFF. Switch all circuit breakers OFF and disconnect main input power. Apply site lockout/tagout and verify isolation before hands-on work.', ['Q']],
            ['QES PWB2100V — Shutdown and safety: Protect the interlocks
Keep safety interlocks functional. Keep the laser enclosure closed on 3D-equipped machines. Do not force the elevator Z axis against its holding brake.', ['Q']],
            ['QES PWB2100V — Shutdown and safety: Prepare the work area
Keep tools and debris clear of the mechanisms. Keep guards in place for energized operational checks. Only qualified personnel may perform electrical checks.', ['Q']],
            ['QES PWB2100V — Electrical: Inspect isolated electrical components
Check terminal screws, connectors and cable lugs for looseness. Inspect cables for stress, damage or deterioration, and relay contacts for arcing or burn marks.', ['Q']],
            ['QES PWB2100V — Electrical: Verify electrical protection
Under the site electrical test procedure, measure incoming voltage at the isolator terminal with a voltmeter. Verify isolator operation, use the ELCB test button, and verify that the MCB can interrupt its circuit.', ['Q']],
            ['QES PWB2100V — Electrical: Verify powered controls
With the machine ready for a guarded test, use diagnostic mode to check each emergency stop and operator push button. Check that all ventilation fans operate.', ['Q']],
            ['QES PWB2100V — General module checks: Before operation
Check for damaged cables, loose or disconnected sensor connectors, and obstructions in the moving path.', ['Q']],
            ['QES PWB2100V — General module checks: During operation
Check for abnormal noise, vibration, loose cable connections and position drift. Observe moving mechanisms from outside the guards.', ['Q']],
            ['QES PWB2100V — General module checks: After operation
Check for excessive motor heating and visible damage to cables or mechanisms. Isolate the machine before handling components.', ['Q']],
            ['QES PWB2100V — Dual XY stage: Clean the glass scale
After servicing, dampen lens tissue, a soft cloth or a cotton swab with a nonabrasive alcohol-based cleaner. Wipe off fingerprints and dirt that could cause Error 54.', ['H']],
            ['QES PWB2100V — Dual XY stage: Check stage screw torque
Use a torque driver on the stage mounting screws. QES values are M3 at 2.0 N·m, M4 at 5.0 N·m and M5 at 12.0 N·m.', ['A']],
            ['QES PWB2100V — Dual XY stage: Check stage movement
During the guarded check, observe stage movement for abnormal noise, vibration or position drift.', ['Q']],
            ['QES PWB2100V — Input/output elevator: Check actuator and ball-screw areas
With the machine isolated, check the Y- and Z-axis actuator areas for visible damage or obstructions.', ['Q']],
            ['QES PWB2100V — Input/output elevator: Check installed screws
Check the installed elevator screws for looseness. Confirm the applicable QES torque before tightening.', ['A']],
            ['QES PWB2100V — Input/output elevator: Check elevator travel
Observe the elevator during guarded travel. Check for irregular motion, abnormal noise or position drift.', ['Q']],
            ['QES PWB2100V — Dual stage loader: Check timing-belt tension
Use a sonic belt tension meter. Position the sensor by the belt, deflect and release the belt, then read the tension. QES settings: width 6 mm/R, mass 2.4 g/mm, span 10 mm. Check against the QES tension value of 0.01 N.', ['H']],
            ['QES PWB2100V — Dual stage loader: Check the linear guide
With the machine isolated, check the loader guide and its moving path for visible damage or obstructions.', ['Q']],
            ['QES PWB2100V — Pusher: Check timing-belt tension
Use a sonic belt tension meter. Position the sensor by the belt, deflect and release the belt, then read the tension. QES settings: width 6 mm/R, mass 2.4 g/mm, span 7 mm. Check against the QES tension value of 0.05 N.', ['H']],
            ['QES PWB2100V — Pusher: Check screw torque and finger alignment
Check from above that the pusher finger is straight and parallel to the holder. If alignment is off, align the finger and recheck it after securing the screws. Use M3 at 2.0 N·m, M4 at 5.0 N·m and M5 at 12.0 N·m.', ['A']],
            ['QES PWB2100V — Pusher: Check the linear guide
With the machine isolated, check the pusher guide and travel path for visible damage or obstructions.', ['Q']],
            ['QES PWB2100V — Auto conversion: Check timing-belt tension
Use a sonic belt tension meter. Position the sensor by the belt, deflect and release the belt, then read the tension. QES settings: width 6 mm/R, mass 2.4 g/mm, span 5 mm. Check against the QES tension value of 0.3 N.', ['H']],
            ['QES PWB2100V — Auto conversion: Check the linear guide and ball screw
With the machine isolated, check the linear guide and ball-screw areas for visible damage or obstructions.', ['Q']],
            ['QES PWB2100V — Input/output conveyor: Check timing-belt tension
Use a sonic belt tension meter. Position the sensor by the belt, deflect and release the belt, then read the tension. QES settings: width 10 mm/R, mass 3.8 g/mm, span 10 mm. Check against the QES tension value of 0.57 N.', ['H']],
            ['QES PWB2100V — Input/output conveyor: Check the drive and travel path
With the machine isolated, check the ball spline, ball screw and angular-gear area for visible damage or obstructions.', ['Q']],
            ['QES PWB2100V — Vision and lighting: Check timing-belt tension
Use a sonic belt tension meter. Position the sensor by the belt, deflect and release the belt, then read the tension. QES settings: width 6 mm/R, mass 2.4 g/mm, span 5 mm. Check against the QES tension value of 0.2 N.', ['H']],
            ['QES PWB2100V — Vision and lighting: Check the ball screw and linear guide
With the machine isolated, check the ball-screw and linear-guide areas for visible damage or obstructions.', ['Q']],
            ['QES PWB2100V — Vision and lighting: Check cables and motion
Check camera and lighting module cables and sensor connections. During guarded travel, check for abnormal noise, vibration and position drift.', ['Q']],
            ['QES PWB2100V — Return to service: Verify readiness and restore operation
Remove tools and debris, reinstall covers and make sure everyone is clear. Initialize at slow speed and check movement. Restore the original speed after the machine operates normally.', ['Q']],
            ['QES PWB2100V — Utilities (OEM)
Check main incoming air gauge and puncher booster gauge against approved machine settings.', ['Q']],
            ['QES PWB2100V — Dual XY stage (OEM)
Lubricate the linear guide with the OEM-specified lubricant. Keep lubricant off the glass scale.', ['A']],
            ['QES PWB2100V — Input/output elevator (OEM)
Lubricate the cylinder shafts and Y/Z ball screws at the OEM service points.', ['A']],
            ['QES PWB2100V — Dual stage loader (OEM)
Lubricate the linear guide at the OEM service points.', ['A']],
            ['QES PWB2100V — Pusher (OEM)
Lubricate the linear guide and ball screw at the OEM service points.', ['A']],
            ['QES PWB2100V — Auto conversion (OEM)
Lubricate the linear guide and ball screw at the OEM service points.', ['A']],
            ['QES PWB2100V — Input/output conveyor (OEM)
Lubricate the ball spline, angular gear and ball screw at the OEM service points.', ['A']],
            ['QES PWB2100V — Vision and lighting (OEM)
Lubricate the linear guide and ball screw at the OEM service points.', ['A']],
            ['IGBT Die Attach 1 — Inspect the nozzles
Use Voyager Head/Changer Setup for safe access. Remove head and changer nozzles. Replace damaged or worn nozzles with identical parts. Check tips for paste buildup.', ['Q']],
            ['IGBT Die Attach 1 — Clean the nozzles
Use 10–20% UIC Nozzle Clean in DI water. Ultrasonically soak for 30–60 minutes at 30 °C. Rinse and dry. Use OEM cleaning wire on persistent deposits on steel or ceramic tips. Replace contaminated compliant tips as applicable. Refit and verify nozzle configuration.', ['Q']],
            ['IGBT Die Attach 1 — Clean and oil splines
Remove the head cover. Pull each spindle down and wipe the spline with a dry swab. Oil with UIC 40833836, leaving its bottom 25.4 mm dry. Cycle by hand five times and wipe excess.', ['Q']],
            ['IGBT Die Attach 1 — Check head regulator
Use the OEM 7-spindle head regulator check. Verify 70 psi. If adjustment is needed, follow the OEM controlled adjustment and recheck after cycling MAIN_VACUUM_CONTROL.', ['H']],
            ['IGBT Die Attach 1 — Verify vacuum and part presence
Use the OEM Discrete IO procedure to activate main vacuum and all spindles. Test each nozzle adapter with the kit gauge. Record readings below 18 inHg. Seal each nozzle for the Part_Presence check and confirm the input changes to green. Deactivate all spindle and main vacuum outputs.', ['H']],
            ['IGBT Die Attach 1 — Clean the nozzle tray
Remove obstructing feeders and access the tray using the OEM maintenance state. Remove tray screws. Brush and vacuum the tray and slide plate. Use an IPA-dampened foam swab for stubborn debris. Refit the tray and feeders and perform Voyager Nozzle Changer Setup.', ['Q', 'H']],
            ['IGBT Die Attach 1 — Remove the head
Power down and lock out the platform. Use a grounded ESD wrist strap. Support the head, disconnect the pneumatic line and harnesses, and disconnect CAGE MOTOR last. Remove lower bolts and loosen upper bolts before lifting the head clear.', ['A']],
            ['IGBT Die Attach 1 — Vacuum belts and clutches
Vacuum accumulated dust at the belts, clutches and spindle drive belts. Use a small brush to move trapped dust toward the vacuum hose.', ['A']],
            ['IGBT Die Attach 1 — Inspect slides and oil plate
Inspect the bottoms of the linear slides and the oil plate. Absorb excess oil with a lint-free cloth to prevent drips onto product.', ['A']],
            ['IGBT Die Attach 1 — Inspect all belts
Check the Z-motor, theta motor, stop bracket, spindle drive, Z-stop brake and shaft sync belts for fraying, missing teeth, tears or missing pieces. Replace damaged belts using the applicable OEM procedure.', ['A']],
            ['IGBT Die Attach 1 — Z-motor belt
Loosen the Z-motor adjustment-plate screw one-half turn to allow the spring to tension the belt. Retighten the screw.', ['A']],
            ['IGBT Die Attach 1 — Theta motor belt
Loosen the three eccentric screws. Set the theta tension tool on the timing pulley and align the plunger mark to the plate edge. Hold the tension and tighten the eccentric screws.', ['A']],
            ['IGBT Die Attach 1 — Stop bracket belts
Loosen both pivot-arm screws one-half turn before tightening either. Let the springs set belt tension, then tighten both screws.', ['A']],
            ['IGBT Die Attach 1 — Spindle drive belts
Remove the oil plate and loosen the Z-pulley bracket screws. Fit the OEM-calibrated tensioner, engage the arm in the bracket notches and turn the knob until the indicators align. Tighten and repeat for each spindle. Perform spindle-height calibration.', ['A']],
            ['IGBT Die Attach 1 — Z-stop brake and shaft sync belts
For the Z-stop brake belt, loosen the tensioner screw one-half turn and retighten after spring tensioning. For the shaft sync belt, access the drive tightener through the clutch housing, loosen one-half turn, then retighten.', ['A']],
            ['IGBT Die Attach 1 — Reinstall the head
Seat the head on the upper mounting bolts, install lower bolts and tighten all mounting bolts. Reconnect the pneumatic line and connect CAGE MOTOR before the other cables. Run applicable Voyager calibrations and verify spindle vacuum.', ['A']],
            ['IGBT Die Attach 1 — Clean and grease Y-rail slides
With servo motion disabled as specified by the OEM, move beams by hand to expose both ends. Wipe the rails and complete a grease exchange through the fittings with Isoflex Topas NCA 52. Distribute the grease and wipe away excess.', ['H']],
            ['IGBT Die Attach 1 — Clean and grease X-rail slides
With servo motion disabled as specified by the OEM, move the carriage by hand to expose both ends. Wipe upper and lower rails. Grease the left and right slide fittings with Isoflex Topas NCA 52. Distribute and remove excess.', ['H']],
            ['IGBT Die Attach 1 — Clean and oil the X/Y stators
Power down and lock out. Expose the stators as specified by the OEM. Wipe with IPA and a lint-free cloth, then apply a thin coat of Mobil Velocite #10 5W oil. Avoid sharp edges and keep oil off the scales.', ['H']],
            ['IGBT Die Attach 1 — Clean the linear X/Y scales
Move the beam or carriage by hand as specified by the OEM to expose all scale surfaces. Wipe with IPA on a clean lint-free cloth. Remove residue with a dry lint-free cloth. Check all applicable beams.', ['H']],
            ['IGBT Die Attach 1 — Clean the hex drive shaft
Press emergency stop and lock out the main air supply. Wipe the shaft with IPA on a clean cloth, then apply a thin coat of Klüber GLY2100 oil. Repeat for all installed modules.', ['H']],
            ['IGBT Die Attach 1 — Clean and oil clevis pins
With the air supply isolated, lift the clamp blade by hand to expose the cylinder shaft. Wipe the shaft, oil both pivots with GLY2100 and cycle the blade by hand. Repeat on the rear and other installed modules.', ['A']],
            ['IGBT Die Attach 1 — Clean the camera lens cover
Gently clean the lens cover with approved optical cleaning solution and lens tissue. Protect the anti-reflective coating.', ['Q']],
            ['IGBT Die Attach 1 — Clean cover air filters
Palm down the machine. Remove the lower corner covers and slide out the filters. Wash in warm soapy water, dry completely and reinstall in their original positions.', ['H']],
            ['IGBT Die Attach 1 — Clean and test ESD covers
If cover cleaning, cover service or ESD verification is required, apply the OEM as-required procedure. Wash with the OEM-approved mild cleaner, rinse and dry. Measure inside and outside cover surfaces at the corners and center. Surface resistance must be below 10⁹ Ω. Check chassis ground paths. Ground-path resistance must not exceed the surface resistance.', ['Q']],
            ['IGBT Die Attach 1 — Test access-cover gas cylinders
With the machine idle and emergency stop pressed, open each access cover to the OEM test position. Verify it stays open or rises fully. A cover that closes without being pushed indicates worn gas cylinders.', ['Q']],
            ['IGBT Die Attach 1 — Verify interlocks
Use the guarded OEM interlock test. Verify Idle with covers closed. Open each access cover in turn and confirm the interlock-violation indication or the prompt to close the doors and press Start.', ['Q']],
            ['IGBT Die Attach 1 — Restore covers and feeders
Remove all tools and cleaning materials. Reinstall feeders, close safety gate fingers over empty slots and close access covers. Restore utilities under the site procedure.', ['Q', 'H', 'A']],
            ['IGBT Die Attach 1 — Verify and release
Perform affected OEM calibrations and approved functional checks. Verify normal machine operation and record findings before release.', ['Q', 'H', 'A']],
            ['IGBT Die Attach 1 — Pneumatic panel filters
Clean and drain the pneumatic panel filters under the applicable OEM procedure.', ['H']],
            ['IGBT Die Attach 1 — Pneumatic main pressure
Check or adjust the main pressure to the installed-machine specification.', ['H']],
            ['IGBT Die Attach 1 — AC chassis safety circuit
Run the OEM AC chassis safety-circuit test.', ['A']],
            ['IGBT Die Attach 1 — RAID operation
Where RAID is installed, verify its status using the OEM Common Computer Assembly procedure.', ['Q']],
            ['IGBT Die Attach feeder — Clean lead-frame feeding area
Remove dust, metal particles, debris, and foreign material from the feeder path, guides, supports, pushers, grippers, and accessible surfaces. Keep the feed path clear.', ['Q']],
            ['IGBT Die Attach feeder — Check lead-frame guides and support
Verify guides, stops, rails, and supports are secure and correctly positioned. Check for burrs, damage, contamination, looseness, or misalignment that could affect feeding.', ['Q']],
            ['IGBT Die Attach feeder — Check pneumatic pressure and leakage
Verify CDA supply is within 60–80 PSI. Inspect tubing, fittings, cylinders, and valves for leakage, damage, or abnormal movement.', ['Q']],
            ['IGBT Die Attach feeder — Functional and safety check
Run a controlled feeding cycle. Verify lead-frame detection, sensors, feeder movement, start/stop, emergency stop, and interlocks. Confirm smooth feeding without abnormal noise, vibration, jams, or alarms.', ['Q']],
            ['IGBT Die Attach feeder — Inspect electrical wiring and connections
Apply LOTO. Inspect accessible terminals, connectors, wiring, grounding, and control components for looseness, heat marks, corrosion, or damage. Tighten to applicable specification.', ['Q']],
            ['IGBT Die Attach feeder — Inspect feeder drive and mechanical components
Check motors/actuators, shafts, bearings, slides, gears, belts/couplings if fitted, brackets, and fasteners for looseness, wear, abnormal vibration, or noise.', ['Q']],
            ['IGBT Die Attach feeder — Inspect lead-frame guides and alignment
Check guide rails, stops, supports, clamps, feeder track, and adjustment points. Verify correct alignment and secure mounting; correct excessive play or interference.', ['Q']],
            ['IGBT Die Attach feeder — Inspect pusher/gripper/transfer mechanism
Check pushers, grippers, cylinders, linkages, rollers, and contact surfaces for wear, contamination, looseness, and smooth repeatable movement.', ['Q']],
            ['IGBT Die Attach feeder — Inspect pneumatic FRL/regulator and valves
Check filter/regulator, solenoid valves, tubing, fittings, cylinders, and air leaks. Verify pressure remains within 60–80 PSI and correct defects.', ['Q']],
            ['IGBT Die Attach feeder — Inspect sensors and sensor brackets
Clean sensor faces and verify correct mounting/alignment. Check lead-frame presence/position sensors, connectors, and brackets for looseness, contamination, or damage.', ['Q']],
            ['IGBT Die Attach feeder — Check lubrication points
Inspect manufacturer-specified lubrication points such as bearings, guides, slides, pivots, and feeder mechanisms. Clean before lubrication and use only the specified lubricant.', ['Q']],
            ['IGBT Die Attach feeder — Full operational verification
Run multiple normal feeding cycles. Verify lead-frame feeding accuracy, sensor response, pneumatic action, transfer sequence, alarms, interlocks, and emergency stop. Record abnormalities.', ['Q']],
            ['IGBT Die Attach feeder — Comprehensive electrical inspection
Perform LOTO. Inspect wiring, terminals, grounding, motor/actuator connections, protection devices, sensors, and control components. Qualified personnel should perform applicable electrical tests according to site/OEM requirements.', ['A']],
            ['IGBT Die Attach feeder — Comprehensive mechanical and pneumatic inspection
Inspect and, where necessary, replace worn guides, bearings, slides, pushers, grippers, cylinders, seals, tubing, fittings, fasteners, and drive components. Renew lubrication per OEM requirements and correct air leaks.', ['A']],
            ['IGBT Die Attach feeder — Safety and performance validation
Verify emergency stop, guards/interlocks, sensors, lead-frame detection, feeding sequence, alarms, start/stop controls, and complete automatic/manual operation. Record findings, corrective actions, and baseline condition.', ['A']],
            ['IGBT Die Attach mounter — Clean magazine and feeding area
Remove dust, board/panel debris, and foreign material from magazine slots, guides, feeder path, pushers, grippers, and accessible surfaces. Keep the feeding path clear.', ['Q']],
            ['IGBT Die Attach mounter — Check magazine loading and guides
Verify magazines are seated correctly and guide rails/stops are secure. Check for obstruction, damage, looseness, or misalignment that may cause feeding jams.', ['Q']],
            ['IGBT Die Attach mounter — Check pneumatic pressure and leakage
Verify CDA supply is within 60–80 PSI. Inspect tubing, fittings, cylinders, and valves for leakage, damage, or abnormal movement.', ['Q']],
            ['IGBT Die Attach mounter — Functional and safety check
Run a controlled feeding cycle. Verify magazine detection, sensors, feeder movement, start/stop, emergency stop, and interlocks. Confirm smooth operation without abnormal noise or alarms.', ['Q']],
            ['IGBT Die Attach mounter — Inspect electrical wiring and connections
Apply LOTO. Inspect accessible terminals, connectors, wiring, grounding, and control components for looseness, heat marks, corrosion, or damage. Tighten to applicable specification.', ['Q']],
            ['IGBT Die Attach mounter — Inspect feeder drive and mechanical components
Check motors/actuators, shafts, bearings, gears, belts/couplings if fitted, brackets, fasteners, and moving mechanisms for looseness, wear, abnormal vibration, or noise.', ['Q']],
            ['IGBT Die Attach mounter — Inspect magazine guides and support mechanism
Check guide rails, magazine supports, stops, clamps, lift/elevator mechanism, and adjustment points. Verify alignment and secure mounting; correct any interference or excessive play.', ['Q']],
            ['IGBT Die Attach mounter — Inspect pusher/gripper/feeding mechanism
Check pushers, grippers, cylinders, linkages, rollers, and contact surfaces for wear, contamination, looseness, and smooth movement.', ['Q']],
            ['IGBT Die Attach mounter — Inspect pneumatic FRL/regulator and valves
Check filter/regulator, solenoid valves, tubing, fittings, cylinders, and air leaks. Verify pressure remains within 60–80 PSI and correct defects.', ['Q']],
            ['IGBT Die Attach mounter — Inspect sensors and sensor brackets
Clean sensor faces and verify correct mounting/alignment. Check magazine presence, position, limit/proximity/photo sensors, connectors, and brackets for looseness or damage.', ['Q']],
            ['IGBT Die Attach mounter — Check lubrication points
Inspect manufacturer-specified lubrication points such as bearings, guides, slides, pivots, and elevator mechanisms. Clean before lubrication and use only the specified lubricant.', ['Q']],
            ['IGBT Die Attach mounter — Full operational verification
Run multiple normal magazine feeding cycles. Verify feeding accuracy, magazine movement, sensor response, pneumatic action, alarms, interlocks, and emergency stop. Record abnormalities.', ['Q']],
            ['IGBT Die Attach mounter — Comprehensive electrical inspection
Perform LOTO. Inspect wiring, terminals, grounding, motor/actuator connections, protection devices, sensors, and control components. Qualified personnel should perform applicable electrical tests according to site/OEM requirements.', ['A']],
            ['IGBT Die Attach mounter — Comprehensive mechanical and pneumatic inspection
Inspect and, where necessary, replace worn bearings, guides, pushers, grippers, cylinders, seals, tubing, fittings, fasteners, and drive components. Renew lubrication according to OEM requirements and correct air leaks.', ['A']],
            ['IGBT Die Attach mounter — Safety and performance validation
Verify emergency stop, guards/interlocks, sensors, magazine detection, feeding sequence, alarms, start/stop controls, and complete automatic/manual operation. Record findings, corrective actions, and baseline condition.', ['A']],
            ['IGBT Die Attach cover — Clean magazine/feeding area and machine surfaces
Remove dust, paper/cover debris, and foreign material from the magazine stack area, feeder path, guides, grippers, and accessible machine surfaces. Keep the feeding path clear.', ['Q']],
            ['IGBT Die Attach cover — Check magazine stack, guides, and feeding path
Verify magazines/stacks are properly positioned and guides/stops are secure. Check for obstruction, misalignment, or excessive wear that may cause feeding jams.', ['Q']],
            ['IGBT Die Attach cover — Check pneumatic pressure and leakage
Verify CDA supply is within 60–80 PSI. Inspect tubing, fittings, cylinders, and valves for leakage, damage, or abnormal movement.', ['Q']],
            ['IGBT Die Attach cover — Functional and safety check
Run a controlled feeding cycle. Verify sensors, magazine detection, feeder movement, start/stop, emergency stop, and interlocks. Confirm smooth operation without abnormal noise or alarms.', ['Q']],
            ['IGBT Die Attach cover — Inspect electrical wiring and connections
Apply LOTO. Inspect accessible terminals, connectors, wiring, grounding, and control components for looseness, heat marks, corrosion, or damage. Tighten to applicable specification.', ['Q']],
            ['IGBT Die Attach cover — Inspect feeder drive and mechanical components
Check motors/actuators, shafts, bearings, pulleys/gears, brackets, fasteners, and moving mechanisms for looseness, wear, abnormal vibration, or noise.', ['Q']],
            ['IGBT Die Attach cover — Inspect magazine guides, stops, and alignment
Check guide rails, magazine supports, stops, clamps, and adjustment points. Verify correct alignment and secure mounting; adjust as necessary to prevent jams.', ['Q']],
            ['IGBT Die Attach cover — Inspect feeder/gripper mechanism
Check grippers, vacuum or mechanical pick-up components (if fitted), cylinders, linkages, and contact surfaces for wear, contamination, and smooth movement.', ['Q']],
            ['IGBT Die Attach cover — Inspect pneumatic FRL/regulator and valves
Check regulator/filter, solenoid valves, tubing, fittings, cylinders, and air leaks. Verify pressure remains within 60–80 PSI and correct defects.', ['Q']],
            ['IGBT Die Attach cover — Inspect sensors and sensor brackets
Clean sensor faces and verify correct mounting/alignment. Check magazine detection, position sensors, connectors, and brackets for looseness or damage.', ['Q']],
            ['IGBT Die Attach cover — Check lubrication points
Inspect manufacturer-specified lubrication points such as bearings, guides, slides, and mechanical pivots. Clean before lubrication and use only the specified lubricant; avoid over-lubrication.', ['Q']],
            ['IGBT Die Attach cover — Full operational verification
Run multiple normal feeding cycles and verify feeding accuracy, magazine handling, sensor response, pneumatic action, alarms, interlocks, and emergency stop. Record any abnormality.', ['Q']],
            ['IGBT Die Attach cover — Comprehensive electrical inspection
Perform LOTO. Inspect electrical wiring, terminals, grounding, motor/actuator connections, protection devices, sensors, and control components. Qualified personnel should perform applicable electrical tests according to site/OEM requirements.', ['A']],
            ['IGBT Die Attach cover — Comprehensive mechanical and pneumatic inspection
Inspect and, where necessary, replace worn bearings, guides, feeder components, grippers, cylinders, seals, tubing, fittings, and fasteners. Renew lubrication according to OEM requirements and correct air leaks.', ['A']],
            ['IGBT Die Attach cover — Safety and performance validation
Verify emergency stop, guards/interlocks, sensors, magazine detection, feeding sequence, alarms, start/stop controls, and complete automatic/manual operation. Record findings, corrective actions, and baseline condition.', ['A']],
            ['IGBT Die Attach output — Clean machine exterior, work area, and accessible surfaces
Remove dust, debris, product residue, and loose particles. Keep sensor/transfer areas clean and unobstructed.', ['Q']],
            ['IGBT Die Attach output — Check pneumatic pressure and air condition
Verify CDA supply is within 60–80 PSI. Check tubing/fittings for leakage, kinks, or damage. Drain moisture from the filter/regulator if fitted.', ['Q']],
            ['IGBT Die Attach output — Inspect sensors and switches
Check photoelectric/proximity sensors for contamination, loose mounting, or damage. Verify sensor indicators and detection are normal.', ['Q']],
            ['IGBT Die Attach output — Inspect moving parts, belts/linear mechanisms, and grippers
Check for abnormal noise, vibration, looseness, binding, or visible wear. Confirm movement is smooth and repeatable.', ['Q']],
            ['IGBT Die Attach output — Functional and safety check
Test start/stop, emergency stop, alarms, and relevant interlocks. Confirm the unloader completes a normal cycle without abnormal alarms.', ['Q']],
            ['IGBT Die Attach output — Inspect and tighten electrical connections
With power isolated, inspect accessible terminals, connectors, wiring, and grounding for looseness, discoloration, heat damage, or corrosion. Tighten to manufacturer specification.', ['Q']],
            ['IGBT Die Attach output — Inspect control panel and cooling/ventilation
Clean dust from panel interior/exterior as appropriate. Check fans, filters, vents, and cabinet temperature/airflow; replace damaged/blocked filters.', ['Q']],
            ['IGBT Die Attach output — Inspect pneumatic FRL/regulator and valves
Check regulator setting, filter condition, tubing, fittings, solenoid valves, and cylinders. Correct leaks and replace damaged tubing/seals as needed.', ['Q']],
            ['IGBT Die Attach output — Inspect mechanical fasteners and frame
Check bolts, nuts, brackets, guide rails, mounting plates, and frame for looseness, cracks, or abnormal wear. Tighten to applicable torque specification.', ['Q']],
            ['IGBT Die Attach output — Inspect lubrication points
Check linear guides, bearings, slides, and other manufacturer-specified lubrication points. Clean before lubricating and use the specified lubricant; do not over-lubricate.', ['Q']],
            ['IGBT Die Attach output — Check sensors and actuator alignment
Verify sensor brackets, stops, grippers, cylinders, and transfer mechanisms are correctly aligned. Confirm repeatable home/end positions.', ['Q']],
            ['IGBT Die Attach output — Check cable carriers and moving cables
Inspect cables for abrasion, pinching, excessive bending, loose connectors, and damaged insulation. Ensure cable routing has adequate movement clearance.', ['Q']],
            ['IGBT Die Attach output — Run full operational verification
Run the equipment through normal/manual cycles. Confirm transfer accuracy, smooth motion, pneumatic response, alarms, interlocks, and emergency stop operation. Record abnormalities.', ['Q']],
            ['IGBT Die Attach output — Comprehensive electrical inspection
Perform LOTO. Inspect wiring, terminals, contactors/relays, power supply, grounding, fuses/breakers, and connectors. Perform electrical tests only with qualified personnel and per site/manufacturer requirements.', ['A']],
            ['IGBT Die Attach output — Comprehensive mechanical and pneumatic overhaul inspection
Inspect guides, bearings, cylinders, grippers, belts/couplings, fasteners, air lines, valves, and seals. Replace worn components and renew lubrication according to the OEM maintenance specification.', ['A']],
            ['IGBT Die Attach output — Safety and performance validation
Verify E-stop, guards/interlocks, sensors, alarms, homing, motion limits, and complete operating sequence. Record baseline condition and corrective actions; update PM history.', ['A']],
        ]],
        'LDT-001' => ['model'=>'PM7DM-L2', 'name'=>'TOTA Leadframe Detach', 'items'=>[
            ['PM7DM-L2 — Clean detach and work area
Remove dust, particles, debris, and foreign material from the detach path, fixtures, guides, clamps/grippers, sensors, and accessible surfaces. Keep the working area clean and unobstructed.', ['Q']],
            ['PM7DM-L2 — Inspect detach mechanism and guides
Check clamps, guides, supports, slides, stops, and contact surfaces for looseness, damage, contamination, burrs, or misalignment. Confirm parts move freely.', ['Q']],
            ['PM7DM-L2 — Check CDA pressure and leakage
Verify CDA supply is within 60–80 PSI. Inspect tubing, fittings, cylinders, and valves for audible/visible leakage, damage, or abnormal movement.', ['Q']],
            ['PM7DM-L2 — Functional and safety check
Run a controlled detach cycle. Verify sensors, actuator sequence, material detection, start/stop, emergency stop, and interlocks. Confirm smooth operation without abnormal noise, jams, or alarms.', ['Q']],
            ['PM7DM-L2 — Inspect electrical wiring and connections
Apply LOTO. Inspect accessible terminals, connectors, wiring, grounding, and control components for looseness, heat marks, corrosion, or damage. Tighten to applicable specification.', ['Q']],
            ['PM7DM-L2 — Inspect drive and actuator components
Check motors/actuators, shafts, bearings, slides, gears, belts/couplings if fitted, brackets, and fasteners for wear, looseness, abnormal vibration, or noise.', ['Q']],
            ['PM7DM-L2 — Inspect detaching mechanism alignment
Check detach tools, clamps, fixtures, guide rails, stops, supports, and adjustment points. Verify alignment, secure mounting, and correct clearances; correct interference or excessive play.', ['Q']],
            ['PM7DM-L2 — Inspect cylinders, clamps and grippers
Check pneumatic cylinders, clamps, grippers, linkages, rollers, and contact surfaces for wear, contamination, looseness, and smooth repeatable movement.', ['Q']],
            ['PM7DM-L2 — Inspect pneumatic FRL/regulator and valves
Check filter/regulator, solenoid valves, tubing, fittings, cylinders, and air leaks. Verify pressure remains within 60–80 PSI and correct defects.', ['Q']],
            ['PM7DM-L2 — Inspect sensors and sensor brackets
Clean sensor faces and verify mounting/alignment. Check part presence/position, limit/proximity/photo sensors, connectors, and brackets for contamination, looseness, or damage.', ['Q']],
            ['PM7DM-L2 — Check lubrication points
Inspect manufacturer-specified lubrication points such as bearings, slides, guides, pivots, and moving mechanisms. Clean before lubrication and use only the specified lubricant.', ['Q']],
            ['PM7DM-L2 — Full operational verification
Run multiple normal detach cycles. Verify detaching quality, repeatability, sensor response, actuator sequence, pneumatic action, alarms, interlocks, and emergency stop. Record abnormalities.', ['Q']],
            ['PM7DM-L2 — Comprehensive electrical inspection
Perform LOTO. Inspect wiring, terminals, grounding, actuator/motor connections, protection devices, sensors, and control components. Qualified personnel should perform applicable electrical tests per site/OEM requirements.', ['A']],
            ['PM7DM-L2 — Comprehensive mechanical and pneumatic inspection
Inspect and, where necessary, replace worn guides, bearings, slides, clamps, grippers, cylinders, seals, tubing, fittings, fasteners, and drive components. Renew lubrication per OEM requirements and correct air leaks.', ['A']],
            ['PM7DM-L2 — Safety and performance validation
Verify emergency stop, guards/interlocks, sensors, material detection, detach sequence, alarms, start/stop controls, and complete automatic/manual operation. Record findings, corrective actions, and baseline condition.', ['A']],
        ]],
        'SPA-001' => ['model'=>'NeoHorizon 03IX', 'name'=>'ASM Stencil Print', 'items'=>[
            ['Leadframe Transfer — Clean conveyor belt and work area
Remove dust, product debris, and foreign material from the belt, rollers, frame, and accessible areas. Keep the conveyor path clear.', ['Q']],
            ['Leadframe Transfer — Check belt/roller operation and safety
Inspect belt for cuts, fraying, contamination, or abnormal wear. Check rollers for smooth rotation. Test start/stop and emergency stop; confirm no abnormal noise, vibration, or alarm.', ['Q']],
            ['Leadframe Transfer — Inspect electrical and drive components
Apply LOTO. Inspect motor, terminals, connectors, wiring, grounding, and drive components for looseness, overheating, damage, or abnormal wear. Tighten connections to applicable specification.', ['Q']],
            ['Leadframe Transfer — Inspect belt, rollers, bearings, and alignment
Check belt tension/tracking, rollers, pulleys, bearings, shafts, and frame alignment. Correct misalignment and lubricate only specified points with the correct lubricant.', ['Q']],
            ['Leadframe Transfer — Inspect pneumatic and sensor systems
Check CDA regulator/filter, tubing, fittings, valves, sensors, brackets, and cable routing. Verify 60–80 PSI where applicable, correct leaks, clean sensors, and verify sensor/interlock operation.', ['Q']],
            ['Leadframe Transfer — Comprehensive electrical and mechanical inspection
Perform LOTO. Inspect motor, wiring, terminals, grounding, belt, rollers, bearings, pulleys, shafts, fasteners, and drive components. Replace worn parts and perform applicable electrical tests by qualified personnel.', ['A']],
            ['Leadframe Transfer — Complete safety and performance validation
Inspect pneumatic/control components and verify emergency stop, guards/interlocks, sensors, start/stop controls, alarms, belt tracking, and complete conveyor sequence. Record findings and corrective actions.', ['A']],
            ['Screen Print — Ball screw — Condition: No damage / Smooth movement', ['H']],
            ['Screen Print — Drive belt — Condition: No damage / Not loose', ['H']],
            ['Screen Print — Transport rail — Condition: Smooth railings', ['H']],
            ['Screen Print — Transport drive belt — Condition: No damage / Not loose', ['H']],
            ['Screen Print — Linear bearing — Condition: No damage / Smooth movement', ['H']],
            ['Screen Print — Linear bearing guide rail — Condition: No damage / Smooth movement', ['H']],
            ['Screen Print — Linear bearing block — Condition: No damage / Smooth movement', ['H']],
            ['Screen Print — Under Screen Cleaner — Condition: Clean', ['H']],
            ['Screen Print — Feed mechanism — Condition: No damage / Smooth movement', ['H']],
            ['Screen Print — Oscillation motor — Condition: Good motor / Clean', ['H']],
            ['Screen Print — Cleaner mechanism — Condition: Functional', ['H']],
            ['Screen Print — Board clamps — Condition: Functional', ['H']],
            ['Screen Print — Tabletop — Condition: Functional', ['H']],
            ['Screen Print — Squeegee Mechanism — Condition: No damage / Smooth movement', ['H']],
            ['Screen Print — Housing — Condition: Clean', ['H']],
            ['Screen Print — Wiring — Condition: Properly harness', ['H']],
        ]],
    ];
}

function importIntegratedLine2027(array &$data): void {
    if (!empty($data['integrated_line_pm_2027_imported'])) return;

    $group = integratedLineChecklists2027();
    $year = 2027;
    $weeks = calendarWeekCount($year);
    $indexes = [];
    $dailyLoad = [];
    foreach ($data['equipment'] as $index => $machine) {
        $code = normalizedMachineId($machine['code']);
        $indexes[$code] = $index;
        if (isset($group[$code])) continue;
        foreach ([APP_YEAR, $year] as $calendarYear) {
            $plan = calendarEquipment($machine, $calendarYear);
            for ($week = 1; $week <= calendarWeekCount($calendarYear); $week++) {
                [$frequency, $date] = pmScheduleOccurrence($plan, $calendarYear, $week);
                if ($frequency === '' || !str_starts_with($date, '2027-')) continue;
                $date = advanceToPreviousScheduleDay(new DateTimeImmutable($date))->format('Y-m-d');
                $dailyLoad[$date] = ($dailyLoad[$date] ?? 0) + 1;
            }
        }
    }

    $targets = [13=>'Q', 26=>'H', 39=>'Q', 52=>'A'];
    $activeEquipment = [];
    foreach (['logs', 'qa_reviews'] as $collection) {
        foreach ($data[$collection] ?? [] as $entry) {
            $log = $collection === 'qa_reviews' ? ($entry['log'] ?? []) : $entry;
            if ((int)($log['year'] ?? APP_YEAR) === $year && isset($targets[(int)($log['week'] ?? 0)])) {
                $activeEquipment[(int)($log['equipment_id'] ?? 0)] = true;
            }
        }
    }
    foreach ($group as $code => $definition) {
        if (isset($indexes[$code]) && isset($activeEquipment[(int)$data['equipment'][$indexes[$code]]['id']])) {
            error_log('Integrated line PM calendar import deferred: an existing target week has PM activity.');
            return;
        }
    }

    $dates = [];
    foreach ($targets as $week => $frequency) {
        $days = [];
        // Prefer weekdays when they have the same load as Saturday.
        for ($day = 1; $day <= 6; $day++) {
            $date = (new DateTimeImmutable())->setISODate($year, $week, $day)->format('Y-m-d');
            if (!str_starts_with($date, '2027-')) continue;
            $days[$date] = $dailyLoad[$date] ?? 0;
        }
        asort($days, SORT_NUMERIC);
        $dates[$week] = array_key_first($days);
    }

    foreach ($group as $code => $definition) {
        $model = modelNumberForMachineId($data, $code) ?: $definition['model'];
        $templateIndex = null;
        foreach ($data['checklist_templates'] as $index => $template) {
            if (strcasecmp(trim($template['model_number']), $model) === 0) {
                $templateIndex = $index;
                break;
            }
        }
        if ($templateIndex === null) {
            $data['checklist_templates'][] = ['id'=>$data['next_checklist_template_id']++, 'model_number'=>$model, 'items'=>[]];
            $templateIndex = array_key_last($data['checklist_templates']);
        }
        $items =& $data['checklist_templates'][$templateIndex]['items'];
        $existingItems = array_fill_keys(array_column($items, 'check_item'), true);
        foreach ($definition['items'] as [$item, $levels]) {
            if (isset($existingItems[$item])) continue;
            $items[] = ['id'=>$data['next_checklist_item_id']++, 'check_item'=>$item, 'frequencies'=>$levels];
            $existingItems[$item] = true;
        }
        unset($items);

        $index = $indexes[$code] ?? null;
        if ($index === null) {
            $data['equipment'][] = ['id'=>$data['next_id']++, 'name'=>$definition['name'], 'code'=>$code, 'schedule'=>[], 'due_dates'=>[]];
            $index = array_key_last($data['equipment']);
        }
        $plan = $data['equipment'][$index]['calendar_by_year'][$year] ?? [];
        $plan['schedule'] = array_pad($plan['schedule'] ?? [], $weeks, '');
        $plan['due_dates'] = array_pad($plan['due_dates'] ?? [], $weeks, '');
        foreach ($targets as $week => $frequency) {
            $plan['schedule'][$week-1] = $frequency;
            $plan['due_dates'][$week-1] = $dates[$week];
        }
        $plan['planned_frequencies'] = array_values(array_unique(array_filter($plan['schedule'])));
        $plan['planned_frequency'] ??= 'Q';
        $plan['planned_due_date'] ??= reset($dates);
        $plan['enrolled_on'] ??= $plan['planned_due_date'];
        $plan['start_week'] ??= array_key_first(array_filter($plan['schedule'])) + 1;
        $data['equipment'][$index]['calendar_by_year'][$year] = $plan;
    }
    $data['integrated_line_pm_2027_imported'] = true;
    saveData($data);
}

function importHellerPm2027(array &$data): void {
    if (!empty($data['heller_pm_2027_imported'])) return;

    $code = 'VRH-001';
    $model = modelNumberForMachineId($data, $code) ?: '1912MK5-VR';
    $sourceItems = [
        ['Clean flux jars
Remove the rear side panels after cooldown and isolation. Clean each cool-pipe flux collection jar at the rear of the bottom frame. Refit jars and check seating.', ['Q']], 
        ['Clean cool-coil assembly
After the COOLDOWN recipe and isolation, disconnect the quick connectors and clamps. Disconnect the thermostat if installed. Remove the coil, then brush-clean the coil and the inside of the outer pipe with approved solvent. Reconnect and check for leaks.', ['H']], 
        ['Prepare water-filter replacement
Identify supply and return valves, sensors and filter bracket. Follow the OEM cooldown and isolation requirements. Shut both water valves and lock them out using the fitted retaining plate.', ['H']], 
        ['Remove and depressurize filter
Access the rear filter assembly and remove it from its bracket. Use a bag or approved containment for residual water. After verifying isolation, relieve residual pressure using the red button before unscrewing the housing. Protect the tray leak sensor.', ['H']], 
        ['Fit water filter
Install the new cartridge, inspect the O-ring or gasket, and hand-tighten the housing without overtightening. Dry the tray. Refit the assembly and reopen water valves under the approved restoration procedure. Check for leaks.', ['H']], 
        ['Clean oxygen sampling tube
Disconnect the oxygen analyzer per the OEM procedure. Clean the sampling port and tube with a wire brush. Inspect the nitrogen filter and replace it if needed. Reconnect and verify sampling.', ['Q']], 
        ['Expose vacuum-door flex hose
After full isolation, remove the top roller-station bracket and mesh belt where the installed design requires them for access.', ['A']], 
        ['Access vacuum-door flex hose
Remove the roller assembly and main conveyor roller station as applicable. Support the door and follow the OEM procedure for safe door movement and actuator isolation.', ['A']], 
        ['Service vacuum-door flex hose
Place a water container below the door before disconnecting the hose. Inspect and replace the hose if needed. Reassemble the roller mechanism in reverse order and check for leaks and belt tracking after restoration.', ['A']], 
        ['Inspect entrance and exit Hula Skirts
Use the OEM hood-lift and isolation sequence. Inspect both skirts. Remove the mounting screws and replace damaged skirts, then refit hardware and close the oven safely.', ['Q']], 
        ['Prepare to clean oven interior
Use a vacuum, lint-free cleanroom cloths and approved cleaner. Complete cooldown and use the OEM hood-lift procedure. The source calls for all zone PVs below 95 °C or room temperature before raising the hood. Verify the safe-service conditions before contact.', ['Q']], 
        ['Clean beneath the mesh belt
From the oven center, carefully lift the isolated belt by hand. Vacuum debris and wipe lower zone grills and wear rods. Work toward the exit and then toward the entrance. Use the OEM access sequence for the vacuum-chamber bottom.', ['Q']], 
        ['Wipe chamber surfaces
With clean gloves, wipe in one direction and change soiled cloths promptly. Use Heller-approved solvent for flux deposits where permitted, such as VIGON RC303 or CYBERSOLV C8502/C8508. Keep liquid away from the catalyst if fitted.', ['Q']], 
        ['Clean rails, grills and seals
Wipe top and bottom end grills, rails and sidewalls. Clean mica and gasket surfaces without damaging them. Lower the mesh belt carefully and verify it is clear of zone barriers.', ['Q']], 
        ['Lubricate chamber gear assemblies
With the oven cooled and isolated, apply Heller grease 4100095 to the designated in-chamber mesh-belt gear assemblies. Use the OEM quantity and application points.', ['H']], 
        ['Inspect door linkage and rollers
Check entrance and exit linkage and graphite bushings for clearance and wear. Follow the OEM roller-removal procedure if service is needed and support moving assemblies before removing hardware.', ['H']], 
        ['Service vacuum valve assembly
After cooldown and isolation, remove the jacket heater and label connectors before disconnecting. Follow the OEM sequence to remove the butterfly valve and center ring. Inspect the center rings, gasket and flapper. Remove contamination with Heller-approved cleaner or replace worn parts. Reassemble and leak-check. Use the applicable OEM procedure for the isolation valve.', ['A']], 
        ['Clean S3 and S7 sensors
Clean the S3 and S7 sensors where fitted. Verify correct sensor response during the controlled functional test.', ['Q']], 
        ['Clean in-chamber areas
Follow the OEM isolation, support and access procedure to remove the vacuum-chamber lid. Clean accessible chamber surfaces and protect the IR panel. Restore the lid and check sealing.', ['A']], 
        ['Inspect conveyor and hardware
Inspect conveyor rails, chains, bearings, shafts, track alignment and width adjustment. Check fasteners, hinges, locks and rollers. Lubricate approved points and verify conveyor speed and tracking.', ['Q']], 
        ['Inspect heating, blowers, cooling and exhaust
Check heating zones, heater wiring and insulation. Inspect and clean blower wheels, housings, fans, heat exchangers, exhaust ducts and filters as applicable. Verify airflow, cooling performance and fume removal.', ['H']], 
        ['Inspect vacuum, N₂ and pneumatics
Check the vacuum pump, door seal, piping and cycle. Inspect N₂ lines and fittings for leaks and verify regulators and flowmeters against approved settings. Where equipped, inspect pneumatic lines, valves and cylinders, verify pressure and drain the air filter.', ['Q']], 
        ['Inspect electrical, controls and safety
With electrical energy isolated, inspect terminals, wiring, grounding, relays, contactors, breakers and power supplies. Check thermocouples, controllers and pressure/vacuum sensors using approved methods. Verify HMI, alarms, interlocks and emergency stops under the site test procedure.', ['Q']], 
        ['Verify reflow process
Restore covers and utilities, then run WAKEUP as applicable. Verify smooth belt movement and straight tracking. Confirm conveyor speed, vacuum-cycle performance and the approved thermal profile using a profiler such as KIC X5.', ['Q']], 
    ];
    $templateIndex = null;
    foreach ($data['checklist_templates'] as $index => $template) {
        if (strcasecmp(trim($template['model_number']), $model) === 0) {
            $templateIndex = $index;
            break;
        }
    }
    if ($templateIndex === null) {
        $data['checklist_templates'][] = ['id'=>$data['next_checklist_template_id']++, 'model_number'=>$model, 'items'=>[]];
        $templateIndex = array_key_last($data['checklist_templates']);
    }
    $items =& $data['checklist_templates'][$templateIndex]['items'];
    $existing = array_fill_keys(array_column($items, 'check_item'), true);
    foreach ($sourceItems as [$item, $levels]) {
        if (isset($existing[$item])) continue;
        $items[] = ['id'=>$data['next_checklist_item_id']++, 'check_item'=>$item, 'frequencies'=>$levels];
    }
    unset($items);

    $equipmentIndex = null;
    $dailyLoad = [];
    $year = 2027;
    foreach ($data['equipment'] as $index => $machine) {
        if (normalizedMachineId($machine['code']) === $code) $equipmentIndex = $index;
        foreach ([APP_YEAR, $year] as $calendarYear) {
            $plan = calendarEquipment($machine, $calendarYear);
            for ($week = 1; $week <= calendarWeekCount($calendarYear); $week++) {
                [$frequency, $date] = pmScheduleOccurrence($plan, $calendarYear, $week);
                if ($frequency === '' || !str_starts_with($date, '2027-')) continue;
                $date = advanceToPreviousScheduleDay(new DateTimeImmutable($date))->format('Y-m-d');
                $dailyLoad[$date] = ($dailyLoad[$date] ?? 0) + 1;
            }
        }
    }

    $plan = $equipmentIndex === null ? [] : ($data['equipment'][$equipmentIndex]['calendar_by_year'][$year] ?? []);
    if (!array_filter($plan['schedule'] ?? []) && !array_filter($plan['due_dates'] ?? [])) {
        $weeks = calendarWeekCount($year);
        $plan['schedule'] = $plan['due_dates'] = array_fill(0, $weeks, '');
        foreach ([13=>'Q', 26=>'H', 39=>'Q', 52=>'A'] as $targetWeek => $frequency) {
            $scheduled = false;
            for ($week = $targetWeek; $week >= $targetWeek-2; $week--) {
                $candidates = [];
                for ($day = 1; $day <= 6; $day++) {
                    $date = (new DateTimeImmutable())->setISODate($year, $week, $day)->format('Y-m-d');
                    if (str_starts_with($date, '2027-') && ($dailyLoad[$date] ?? 0) < 3) {
                        $candidates[$date] = $dailyLoad[$date] ?? 0;
                    }
                }
                if (!$candidates) continue;
                asort($candidates, SORT_NUMERIC);
                $date = array_key_first($candidates);
                $plan['schedule'][$week-1] = $frequency;
                $plan['due_dates'][$week-1] = $date;
                $dailyLoad[$date] = $candidates[$date] + 1;
                $scheduled = true;
                break;
            }
            if (!$scheduled) {
                error_log('Heller 2027 PM import deferred: no date within the daily limit for WW'.$targetWeek);
                return;
            }
        }
        $plan['planned_frequency'] = 'Q';
        $plan['planned_frequencies'] = ['Q', 'H', 'A'];
        $plan['planned_due_date'] = current(array_filter($plan['due_dates']));
        $plan['enrolled_on'] = $plan['planned_due_date'];
        $plan['start_week'] = array_key_first(array_filter($plan['schedule'])) + 1;
        if ($equipmentIndex === null) {
            $data['equipment'][] = ['id'=>$data['next_id']++, 'name'=>'Heller 1912MK5-VR Vacuum Reflow Oven', 'code'=>$code, 'schedule'=>[], 'due_dates'=>[]];
            $equipmentIndex = array_key_last($data['equipment']);
        }
        $data['equipment'][$equipmentIndex]['calendar_by_year'][$year] = $plan;
    }

    $data['heller_pm_2027_imported'] = true;
    saveData($data);
}

function importAdditionalMachines2027(array &$data): void {
    if (!empty($data['plv002_wbk002_calendar_imported'])) return;
    $year = 2027;
    $weeks = calendarWeekCount($year);
    $reference = importedPmCalendar()[$year];
    $machines = [
        'PLV-002'=>['PLV-001', 'Plasma Cleaner (Vision Semicon)', [4, 6, 5, 3, 1, 2]],
        'WBK-002'=>['WBK-001', 'Copper Wirebonder (K&S PowerNexx)', [6, 3, 4, 5, 1, 2]],
    ];
    $firstDate = (new DateTimeImmutable())->setISODate($year, 1)->format('Y-m-d');
    $lastDate = (new DateTimeImmutable())->setISODate($year, $weeks, 6)->format('Y-m-d');
    $indexes = $dailyLoad = [];
    foreach ($data['equipment'] as $index => $machine) {
        $indexes[normalizedMachineId($machine['code'])] = $index;
        foreach ([APP_YEAR, $year] as $calendarYear) {
            $plan = calendarEquipment($machine, $calendarYear);
            for ($week = 1; $week <= calendarWeekCount($calendarYear); $week++) {
                [$frequency, $date] = pmScheduleOccurrence($plan, $calendarYear, $week);
                if ($frequency === '' || $date === '') continue;
                $date = advanceToPreviousScheduleDay(new DateTimeImmutable($date))->format('Y-m-d');
                if ($date < $firstDate || $date > $lastDate) continue;
                $dailyLoad[$date] = ($dailyLoad[$date] ?? 0) + 1;
            }
        }
    }
    $newPlans = [];
    foreach ($machines as $code => [$referenceCode, $name, $dayOrder]) {
        $index = $indexes[$code] ?? null;
        $plan = $index === null ? [] : ($data['equipment'][$index]['calendar_by_year'][$year] ?? []);
        if (array_filter($plan['schedule'] ?? []) || array_filter($plan['due_dates'] ?? [])) continue;
        $plan['schedule'] = $plan['due_dates'] = array_fill(0, $weeks, '');
        $referenceIndex = $indexes[$referenceCode] ?? null;
        $currentReference = $referenceIndex === null ? null : calendarEquipment($data['equipment'][$referenceIndex], $year);
        foreach ($reference[$referenceCode] as $week => [$referenceDate, $frequency]) {
            if ($currentReference) {
                [, $liveDate] = pmScheduleOccurrence($currentReference, $year, $week);
                if ($liveDate !== '') $referenceDate = $liveDate;
            }
            $choices = [];
            foreach ($dayOrder as $day) {
                $date = (new DateTimeImmutable())->setISODate($year, $week, $day)->format('Y-m-d');
                $load = $dailyLoad[$date] ?? 0;
                if ($load >= 3) continue;
                $choices[$date] = [!str_starts_with($date, '2027-'), $date === $referenceDate, $load];
            }
            if (!$choices) {
                error_log('2027 PM import deferred: no daily capacity for '.$code.' WW'.$week);
                return;
            }
            asort($choices);
            $date = array_key_first($choices);
            $dailyLoad[$date] = ($dailyLoad[$date] ?? 0) + 1;
            $plan['schedule'][$week-1] = $frequency;
            $plan['due_dates'][$week-1] = $date;
        }
        $plan['planned_frequencies'] = array_values(array_unique(array_filter($plan['schedule'])));
        $plan['planned_frequency'] = 'W';
        $plan['planned_due_date'] = $plan['due_dates'][0];
        $plan['enrolled_on'] = $plan['planned_due_date'];
        $plan['start_week'] = 1;
        $newPlans[$code] = $plan;
    }
    foreach ($newPlans as $code => $plan) {
        $index = $indexes[$code] ?? null;
        if ($index === null) {
            $data['equipment'][] = ['id'=>$data['next_id']++, 'name'=>$machines[$code][1], 'code'=>$code, 'schedule'=>[], 'due_dates'=>[]];
            $index = array_key_last($data['equipment']);
        }
        $data['equipment'][$index]['calendar_by_year'][$year] = $plan;
    }
    $data['plv002_wbk002_calendar_imported'] = true;
    saveData($data);
}

function pmApiMachinePayload(array $data, int $year, string $today): array {
    $machines = [];
    $auxByMachineId = [];
    foreach (($data['aux_information'] ?? []) as $auxRow) {
        $values = normalizeAuxInformationRow(is_array($auxRow['values'] ?? null) ? $auxRow['values'] : []);
        $machineId = trim((string)$values[0]);
        if ($machineId !== '') $auxByMachineId[normalizedMachineId($machineId)] = $values;
    }

    $completed = [];
    foreach (($data['logs'] ?? []) as $log) {
        $key = (int)($log['year'] ?? APP_YEAR).'|'.(int)($log['equipment_id'] ?? 0).'|'.(int)($log['week'] ?? 0);
        $completed[$key] = $log;
    }

    $machinesById = [];
    foreach (($data['equipment'] ?? []) as $baseEquipment) {
        $equipment = calendarEquipment($baseEquipment, $year);
        $machineId = trim((string)($equipment['code'] ?? ''));
        $aux = $auxByMachineId[normalizedMachineId($machineId)] ?? array_fill(0, 9, '');
        $tasks = [];
        $weeks = calendarWeekCount($year);
        for ($week = 1; $week <= $weeks; $week++) {
            [$frequency, $dueDate] = pmScheduleOccurrence($equipment, $year, $week);
            if ($frequency === '' || $dueDate === '') continue;
            $key = $year.'-'.(int)$equipment['id'].'-'.$week;
            $logKey = $year.'|'.(int)$equipment['id'].'|'.$week;
            $review = $data['qa_reviews'][$key] ?? null;
            // Returned PMs are shown in the top priority correction table,
            // not duplicated in the routine PM Due List.
            if (($review['status'] ?? '') === 'returned') continue;
            $log = $completed[$logKey] ?? null;
            $callbackKey = $log !== null ? callbackReviewKey($log) : '';
            $callbackReview = $callbackKey !== '' ? ($data['qa_reviews'][$callbackKey] ?? null) : null;
            if (($callbackReview['type'] ?? '') === 'callback'
                && in_array(($callbackReview['status'] ?? ''), ['pending', 'returned'], true)) {
                // Keep callback work visible even though the original PM log is completed.
                $status = 'CALLBACK';
            } elseif ($log !== null) {
                $status = 'COMPLETED';
            } elseif (($review['status'] ?? '') === 'pending') {
                $status = 'QA_APPROVAL';
            } elseif (($review['status'] ?? '') === 'returned') {
                $status = 'QA_RETURNED';
            } elseif (hasPmOverdueOverride($year, $week, $dueDate, $today)) {
                $status = 'OVERDUE_EXEMPT';
            } elseif ($dueDate < $today) {
                $status = 'OVERDUE';
            } elseif ($dueDate === $today) {
                $status = 'DUE_TODAY';
            } else {
                $status = 'UPCOMING';
            }
            $tasks[] = [
                'year' => $year,
                'work_week' => $week,
                'frequency' => $frequency,
                'due_date' => $dueDate,
                'status' => $status,
                'completed_on' => $log['completed_on'] ?? ($review['log']['completed_on'] ?? null),
                'completed_by' => $log['technician'] ?? ($review['log']['technician'] ?? null),
                'qa_submitted_at' => $review['log']['created_at'] ?? null,
                'qa_reviewed_at' => $log['qa_approval']['reviewed_at'] ?? ($review['review']['reviewed_at'] ?? null),
                'qa_reviewer' => $log['qa_approval']['reviewer'] ?? ($review['review']['reviewer'] ?? null),
                'qa_comment' => $log['qa_approval']['comment'] ?? ($review['review']['comment'] ?? null),
                'callback_status' => $callbackReview['status'] ?? null,
                'callback_submitted_at' => $callbackReview['log']['created_at'] ?? null,
                'callback_submitted_by' => $callbackReview['log']['technician'] ?? null,
                'callback_remarks' => $callbackReview['log']['remarks'] ?? null,
            ];
        }

        $priority = ['CALLBACK'=>1, 'QA_APPROVAL'=>2, 'QA_RETURNED'=>3, 'OVERDUE'=>4, 'DUE_TODAY'=>5, 'UPCOMING'=>6, 'OVERDUE_EXEMPT'=>7, 'COMPLETED'=>8];
        $outstanding = array_values(array_filter($tasks, fn($task) => $task['status'] !== 'COMPLETED'));
        usort($outstanding, function($a, $b) use ($priority) {
            $rank = ($priority[$a['status']] ?? 99) <=> ($priority[$b['status']] ?? 99);
            return $rank !== 0 ? $rank : strcmp($a['due_date'], $b['due_date']);
        });
        $currentStatus = $outstanding[0]['status'] ?? (count($tasks) ? 'COMPLETED' : 'NO_SCHEDULE');
        $counts = array_fill_keys(['CALLBACK','QA_APPROVAL','QA_RETURNED','OVERDUE','DUE_TODAY','UPCOMING','OVERDUE_EXEMPT','COMPLETED'], 0);
        foreach ($tasks as $task) $counts[$task['status']]++;
        $machines[] = [
            'machine_id' => $machineId,
            'equipment_id' => (int)($equipment['id'] ?? 0),
            'machine_name' => (string)($aux[1] !== '' ? $aux[1] : ($equipment['name'] ?? '')),
            'equipment_name' => (string)($equipment['name'] ?? ''),
            'associated_process' => (string)$aux[2],
            'serial_number' => (string)$aux[3],
            'category' => (string)$aux[4],
            'station' => (string)$aux[5],
            'location' => (string)$aux[6],
            'model_number' => (string)$aux[7],
            'manufacturing_date' => (string)$aux[8],
            'status' => $currentStatus,
            'next_due_date' => $outstanding[0]['due_date'] ?? null,
            'status_counts' => $counts,
            'pm_tasks' => $tasks,
        ];
        if ($machineId !== '') $machinesById[normalizedMachineId($machineId)] = true;
    }

    // Include auxiliary-only machines too, even when they have no PM schedule record.
    foreach (($data['aux_information'] ?? []) as $auxRow) {
        $values = normalizeAuxInformationRow(is_array($auxRow['values'] ?? null) ? $auxRow['values'] : []);
        $machineId = trim((string)$values[0]);
        if ($machineId === '' || isset($machinesById[normalizedMachineId($machineId)])) continue;
        $machines[] = [
            'machine_id'=>$machineId, 'equipment_id'=>null,
            'machine_name'=>(string)$values[1], 'equipment_name'=>'',
            'associated_process'=>(string)$values[2], 'serial_number'=>(string)$values[3],
            'category'=>(string)$values[4], 'station'=>(string)$values[5],
            'location'=>(string)$values[6], 'model_number'=>(string)$values[7],
            'manufacturing_date'=>(string)$values[8], 'status'=>'NO_SCHEDULE',
            'next_due_date'=>null,
            'status_counts'=>['CALLBACK'=>0,'QA_APPROVAL'=>0,'QA_RETURNED'=>0,'OVERDUE'=>0,'DUE_TODAY'=>0,'UPCOMING'=>0,'OVERDUE_EXEMPT'=>0,'COMPLETED'=>0],
            'pm_tasks'=>[],
        ];
    }
    return $machines;
}

function serveMachineApi(array $data): void {
    $configuredToken = trim((string)getenv('PM_API_TOKEN'));
    if ($configuredToken === '') {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok'=>false, 'error'=>'Machine API is not configured. Set PM_API_TOKEN in the server environment.']);
        exit;
    }
    $authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    $providedToken = '';
    if (preg_match('/^Bearer\s+(.+)$/i', trim($authorization), $matches)) $providedToken = trim($matches[1]);
    if ($providedToken === '') $providedToken = trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ''));
    if ($providedToken === '' || !hash_equals($configuredToken, $providedToken)) {
        http_response_code(401);
        header('WWW-Authenticate: Bearer');
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok'=>false, 'error'=>'A valid API token is required.']);
        exit;
    }

    $path = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
    $apiMode = (string)($_GET['api'] ?? '');
    $machineId = trim((string)($_GET['machine_id'] ?? ''));
    if ($apiMode === '' && preg_match('~/api/machines/?$~', $path)) $apiMode = 'machines';
    if ($apiMode === '' && preg_match('~/api/machines/([^/]+)/?$~', $path, $matches)) {
        $apiMode = 'machine'; $machineId = rawurldecode($matches[1]);
    }
    $year = (int)($_GET['year'] ?? (int)date('o'));
    if (!in_array($year, PM_CALENDAR_YEARS, true)) $year = (int)date('o');
    if (!in_array($year, PM_CALENDAR_YEARS, true)) $year = APP_YEAR;
    if (!in_array($apiMode, ['machines','machine'], true)) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok'=>false, 'error'=>'API endpoint not found.']);
        exit;
    }

    $machines = pmApiMachinePayload($data, $year, date('Y-m-d'));
    if ($apiMode === 'machine') {
        if ($machineId === '') {
            http_response_code(400);
            $result = ['ok'=>false, 'error'=>'machine_id is required.'];
        } else {
            $found = null;
            foreach ($machines as $machine) if (normalizedMachineId((string)$machine['machine_id']) === normalizedMachineId($machineId)) { $found = $machine; break; }
            if ($found === null) { http_response_code(404); $result = ['ok'=>false, 'error'=>'Machine not found.']; }
            else $result = ['ok'=>true, 'year'=>$year, 'machine'=>$found];
        }
    } else {
        $result = ['ok'=>true, 'year'=>$year, 'count'=>count($machines), 'machines'=>$machines];
    }
    if (isset($GLOBALS['dataLock']) && is_resource($GLOBALS['dataLock'])) { flock($GLOBALS['dataLock'], LOCK_UN); fclose($GLOBALS['dataLock']); }
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// Historical reporting override for the 2026 schedule. These occurrences
// remain scheduled and require an actual log to count as completed.
function hasPmOverdueOverride(int $year, int $week, string $dueDate, string $today): bool {
    return $year === 2026 && $week >= 1 && $week <= 49 && $dueDate !== '' && $dueDate < $today;
}

function pmScheduleOccurrence(array $eq, int $year, int $week): array {
    $frequency=(string)($eq['schedule'][$week-1]??'');
    $dueDate=(string)($eq['due_dates'][$week-1]??'');
    if ($week < ($eq['explicit_calendar_from_week'] ?? PHP_INT_MAX) && ($eq['schedule_mode']??'')!=='enrollment_combined' && ($frequency==='' || $dueDate==='')) {
        $recurrenceFrequency=(string)($eq['planned_frequency']??'');
        $dueDate=dueOccurrenceForWorkWeek((string)($eq['planned_due_date']??''),$recurrenceFrequency,$year,$week)??'';
        if ($frequency==='') $frequency=$recurrenceFrequency;
    }
    return [$frequency, $dueDate];
}

function callbackReviewKey(array $log): string {
    return 'callback-'.hash('sha256', serialize([
        $log['year'] ?? null, $log['equipment_id'], $log['week'],
        $log['created_at'] ?? null, $log['completed_on'] ?? null, $log['user_id'] ?? null,
    ]));
}

function applyCallback(array &$log, array $submission, ?array $qaApproval = null): int {
    $number = count($log['callback_history'] ?? []) + 1;
    $entry = [
        'callback_no'=>$number,
        'updated_at'=>date('c'),
        'updated_by'=>$submission['technician'],
        'user_id'=>$submission['user_id'],
        'action_remarks'=>$submission['remarks'],
        'previous_checklist'=>$log['checklist'],
        'previous_overall_remarks'=>(string)($log['remarks'] ?? ''),
    ];
    if ($qaApproval !== null) {
        $entry['qa_approval'] = $qaApproval;
        $entry['submitted_at'] = $submission['created_at'];
    }
    $log['callback_history'][] = $entry;
    $log['checklist'] = $submission['checklist'];
    $log['last_callback_action'] = $submission['remarks'];
    $log['last_callback_at'] = $entry['updated_at'];
    $log['last_callback_by'] = $submission['technician'];
    return $number;
}

function saveData(array $data): void {
    if (pm_db_enabled()) {
        $expected = $GLOBALS['PM_DB_REVISION'] ?? null;
        if (!is_int($expected)) {
            throw new RuntimeException('Database state was not loaded before saving. Refresh the page and try again.');
        }
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $stmt = pm_db()->prepare('UPDATE pm_app_state SET data = CAST(:data AS JSONB), revision = revision + 1, updated_at = NOW() WHERE id = 1 AND revision = :revision');
        $stmt->execute([':data' => $json, ':revision' => $expected]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('The data changed in another session. Nothing was overwritten. Refresh the page and repeat your last action.');
        }
        $GLOBALS['PM_DB_REVISION'] = $expected + 1;
        return;
    }

    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $directory = dirname(DATA_FILE);
    if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('Cannot create the application data directory.');
    }

    // Write to a temporary file first. The bundled seed JSON is never used as
    // the write target; only the separate live-data file is updated.
    $temporaryFile = DATA_FILE . '.tmp.' . bin2hex(random_bytes(6));
    $written = file_put_contents($temporaryFile, $json, LOCK_EX);
    if ($written === false || $written !== strlen($json)) {
        if (is_file($temporaryFile)) @unlink($temporaryFile);
        throw new RuntimeException('Could not write the complete PM data file. Existing data was left unchanged.');
    }
    @chmod($temporaryFile, 0664);

    // POSIX rename replaces atomically. On Windows, move the old live file to
    // a recoverable backup first because rename() cannot replace an existing file.
    if (PHP_OS_FAMILY === 'Windows' && is_file(DATA_FILE)) {
        $backupFile = DATA_FILE . '.bak';
        if (is_file($backupFile)) @unlink($backupFile);
        if (!@rename(DATA_FILE, $backupFile)) {
            @unlink($temporaryFile);
            throw new RuntimeException('Could not protect the previous PM data file. No data was overwritten.');
        }
        if (!@rename($temporaryFile, DATA_FILE)) {
            @rename($backupFile, DATA_FILE);
            @unlink($temporaryFile);
            throw new RuntimeException('Could not finish saving PM data. The previous data file was restored.');
        }
    } elseif (!@rename($temporaryFile, DATA_FILE)) {
        @unlink($temporaryFile);
        throw new RuntimeException('Could not replace the live PM data file. Existing data was left unchanged.');
    }
}

function loadData(): array {
    if (pm_db_enabled()) {
        $stmt = pm_db()->query('SELECT data, revision FROM pm_app_state WHERE id = 1');
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('PostgreSQL has not been initialized. The existing JSON data was not changed. Check the database bootstrap logs.');
        }
        $data = json_decode((string)$row['data'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new RuntimeException('PostgreSQL contains invalid application data. No reset was attempted.');
        $GLOBALS['PM_DB_REVISION'] = (int)$row['revision'];
    } else {
        if (!file_exists(DATA_FILE)) {
            // First run: migrate the existing bundled/local JSON into the live
            // data location without modifying or deleting the original file.
            $seedPath = is_file(BUNDLED_DATA_FILE) ? BUNDLED_DATA_FILE : '';
            $seedRaw = $seedPath !== '' ? file_get_contents($seedPath) : false;
            if ($seedRaw !== false && trim($seedRaw) !== '') {
                $seedData = json_decode($seedRaw, true);
                if (!is_array($seedData)) {
                    throw new RuntimeException('The bundled pm_schedule_data.json is invalid. It was left untouched and no empty data was created.');
                }
                saveData($seedData);
            } else {
                saveData(initialData());
            }
        }
        $rawData = file_get_contents(DATA_FILE);
        $data = $rawData !== false ? json_decode($rawData, true) : null;
        if (!is_array($data)) { throw new RuntimeException('The live PM data file is invalid or unreadable. It was not replaced with empty data.'); }
    }

    // Keep the full existing dataset when updating the source revision. The former
    // migration rebuilt the top-level structure and could discard users, audit
    // history, auxiliary records, checklist templates, and logs for unmatched IDs.
    if (($data['source_revision'] ?? '') !== SOURCE_REVISION) {
        $old = $data;
        $fresh = initialData();
        $oldEquipment = is_array($old['equipment'] ?? null) ? $old['equipment'] : [];
        $byCode = []; $byName = [];
        foreach ($oldEquipment as $item) {
            if (!is_array($item)) continue;
            $code = strtoupper(trim((string)($item['code'] ?? '')));
            $name = equipmentKey((string)($item['name'] ?? ''));
            if ($code !== '') $byCode[$code] = $item;
            if ($name !== '') $byName[$name] = $item;
        }
        $usedIds = [];
        foreach ($oldEquipment as $item) if (is_array($item) && isset($item['id'])) $usedIds[(int)$item['id']] = true;
        $nextId = max((int)($old['next_id'] ?? 1), ($usedIds ? max(array_keys($usedIds)) + 1 : 1));
        $mergedEquipment = [];
        $matchedOldIds = [];
        foreach ($fresh['equipment'] as $base) {
            $code = strtoupper(trim((string)$base['code']));
            $name = equipmentKey((string)$base['name']);
            $matched = ($code !== '' ? ($byCode[$code] ?? null) : null) ?? ($byName[$name] ?? null);
            if (is_array($matched)) {
                if (isset($matched['id'])) $matchedOldIds[(int)$matched['id']] = true;
                $merged = array_merge($base, $matched);
                $merged['due_dates'] = array_pad(array_slice($matched['due_dates'] ?? $base['due_dates'], 0, 52), 52, '');
                $mergedEquipment[] = $merged;
            } else {
                $base['id'] = $nextId++;
                $mergedEquipment[] = $base;
            }
        }
        $knownCodes = array_fill_keys(array_map(fn($item) => strtoupper(trim((string)($item['code'] ?? ''))), $mergedEquipment), true);
        foreach ($oldEquipment as $item) {
            if (!is_array($item)) continue;
            $oldId = (int)($item['id'] ?? 0);
            $code = strtoupper(trim((string)($item['code'] ?? '')));
            if (!isset($matchedOldIds[$oldId]) && ($code === '' || !isset($knownCodes[$code]))) $mergedEquipment[] = $item;
        }
        $data = array_merge($fresh, $old);
        $data['equipment'] = $mergedEquipment;
        $data['next_id'] = max($nextId, 1 + max(array_map(fn($item) => (int)($item['id'] ?? 0), $mergedEquipment)));
        $data['source_revision'] = SOURCE_REVISION;
        saveData($data);
    }
    return $data;
}

function procedureModelKey(string $model): string {
    return normalizedMachineId($model) === 'ESEC2100HSI' ? 'ESEC2100HSI' : strtoupper(trim($model));
}

function procedureEquipmentOptions(array $data): array {
    $options = [];
    foreach ($data['aux_information'] ?? [] as $row) {
        $values = normalizeAuxInformationRow($row['values'] ?? []);
        if ($values[1] === '' || $values[4] === '' || $values[7] === '') continue;
        $options[$row['id']] = ['machine'=>$values[1], 'category'=>$values[4], 'model'=>$values[7], 'code'=>$values[0]];
    }
    uasort($options, fn($a,$b) => strnatcasecmp($a['machine'].' '.$a['code'], $b['machine'].' '.$b['code']));
    return $options;
}

/** Cloudflare R2 storage for procedure PDFs (S3-compatible). */
function procedureR2Configured(): bool {
    foreach (['R2_ACCOUNT_ID', 'R2_ACCESS_KEY_ID', 'R2_SECRET_ACCESS_KEY', 'R2_BUCKET'] as $key) {
        if (trim((string)getenv($key)) === '') return false;
    }
    return true;
}

function procedureR2Client(): ?\Aws\S3\S3Client {
    if (!procedureR2Configured() || !class_exists(\Aws\S3\S3Client::class)) return null;
    static $client = null;
    if ($client === null) {
        $account = trim((string)getenv('R2_ACCOUNT_ID'));
        $client = new \Aws\S3\S3Client([
            'version' => 'latest',
            'region' => 'auto',
            'endpoint' => 'https://' . $account . '.r2.cloudflarestorage.com',
            'use_path_style_endpoint' => true,
            'credentials' => [
                'key' => (string)getenv('R2_ACCESS_KEY_ID'),
                'secret' => (string)getenv('R2_SECRET_ACCESS_KEY'),
            ],
            'http' => ['connect_timeout' => 10, 'timeout' => 60],
        ]);
    }
    return $client;
}

function procedureR2Key(string $file, string $prefix = 'pm-procedures'): string {
    if (!in_array($prefix, ['pm-procedures', 'user-manuals'], true)) return '';
    if (!preg_match('/^[a-f0-9]{32}\.pdf$/D', $file)) return '';
    return $prefix . '/' . $file;
}

function uploadProcedurePdfToR2(string $temporaryPath, string $file, string $prefix = 'pm-procedures'): bool {
    $client = procedureR2Client();
    $key = procedureR2Key($file, $prefix);
    if (!$client || $key === '' || !is_file($temporaryPath)) return false;
    try {
        $client->putObject([
            'Bucket' => (string)getenv('R2_BUCKET'),
            'Key' => $key,
            'SourceFile' => $temporaryPath,
            'ContentType' => 'application/pdf',
            'Metadata' => ['purpose' => $prefix === 'user-manuals' ? 'user-manual' : 'pm-procedure'],
        ]);
        return true;
    } catch (\Throwable $exception) {
        error_log('Cloudflare R2 procedure upload failed: ' . $exception->getMessage());
        return false;
    }
}

function readProcedurePdfFromR2(string $key, string $prefix = 'pm-procedures'): ?string {
    $client = procedureR2Client();
    if (!$client || $key === '' || $key !== procedureR2Key(basename($key), $prefix)) return null;
    try {
        $result = $client->getObject(['Bucket' => (string)getenv('R2_BUCKET'), 'Key' => $key]);
        return $result['Body']->getContents();
    } catch (\Throwable $exception) {
        error_log('Cloudflare R2 procedure read failed: ' . $exception->getMessage());
        return null;
    }
}

function deleteProcedurePdfFromR2(string $key, string $prefix = 'pm-procedures'): void {
    $client = procedureR2Client();
    if (!$client || $key === '' || $key !== procedureR2Key(basename($key), $prefix)) return;
    try {
        $client->deleteObject(['Bucket' => (string)getenv('R2_BUCKET'), 'Key' => $key]);
    } catch (\Throwable $exception) {
        error_log('Cloudflare R2 procedure delete failed: ' . $exception->getMessage());
    }
}

function procedureDirectory(bool $create = false, ?string $location = null): string {
    $webRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    if ($webRoot === false || $webRoot === '') return '';
    $configuredPath = getenv('PM_PROCEDURE_DIR');
    $dataRoot = trim((string)getenv('PM_DATA_DIR'));
    $directory = $location ?? ($configuredPath ?: ($dataRoot !== '' ? rtrim($dataRoot,'/\\').DIRECTORY_SEPARATOR.'pm_procedures' : dirname($webRoot).DIRECTORY_SEPARATOR.'pm_procedures_'.substr(hash('sha256', __DIR__), 0, 12)));
    if ($create && !is_dir($directory) && !@mkdir($directory, 0700, true)) return '';
    $resolved = realpath($directory);
    if ($resolved === false || !is_dir($resolved)) return '';
    $root = str_replace('\\', '/', $webRoot);
    $destination = str_replace('\\', '/', $resolved);
    if (DIRECTORY_SEPARATOR === '\\') {
        $root = strtolower($root);
        $destination = strtolower($destination);
    }
    return $destination === $root || str_starts_with($destination.'/', rtrim($root,'/').'/') ? '' : $resolved;
}

function procedureFolderSegment(string $value): string {
    $value = trim($value);
    $value = preg_replace('/[^A-Za-z0-9._ -]+/', '-', $value) ?? '';
    $value = preg_replace('/[ ._-]+/', '-', $value) ?? '';
    $value = trim($value, '-.');
    return $value !== '' ? substr($value, 0, 80) : 'Unspecified';
}

function procedureFilePath(string $directory, string $file, string $category = '', string $machine = '', string $model = '', bool $createFolders = false): string {
    if ($directory === '' || !preg_match('/^[a-f0-9]{32}\\.pdf$/D', $file)) return '';
    $root = rtrim($directory, '/\\');
    if ($category !== '' && $machine !== '' && $model !== '') {
        $folder = $root . DIRECTORY_SEPARATOR . procedureFolderSegment($category)
            . DIRECTORY_SEPARATOR . procedureFolderSegment($machine)
            . DIRECTORY_SEPARATOR . procedureFolderSegment($model);
        if ($createFolders && !is_dir($folder) && !@mkdir($folder, 0700, true)) return '';
        $resolvedFolder = realpath($folder);
        $resolvedRoot = realpath($root);
        if ($resolvedFolder === false || $resolvedRoot === false || !is_dir($resolvedFolder)
            || !str_starts_with($resolvedFolder . DIRECTORY_SEPARATOR, $resolvedRoot . DIRECTORY_SEPARATOR)) return '';
        $path = $resolvedFolder . DIRECTORY_SEPARATOR . $file;
        if (file_exists($path)) return is_link($path) ? '' : $path;
        // Backward compatibility for PDFs uploaded before category folders were introduced.
        $legacyPath = $root . DIRECTORY_SEPARATOR . $file;
        return is_file($legacyPath) && !is_link($legacyPath) ? $legacyPath : $path;
    }
    // Backward compatibility: older uploads were stored directly in pm_procedures.
    $legacyPath = $root . DIRECTORY_SEPARATOR . $file;
    return is_link($legacyPath) ? '' : $legacyPath;
}

function storedProcedurePdfPath(string $directory, array $procedure): string {
    $file = (string)($procedure['file'] ?? '');
    if ($directory === '' || !preg_match('/^[a-f0-9]{32}\.pdf$/D', $file)) return '';
    $location = $procedure['pdf_location'] ?? $procedure;
    $path = procedureFilePath($directory, $file, (string)($location['category'] ?? ''),
        (string)($location['machine'] ?? ''), (string)($location['model'] ?? ''));
    if ($path !== '' && is_file($path) && is_readable($path)) return $path;

    $root = realpath($directory);
    if ($root === false) return '';
    $legacyPath = $root . DIRECTORY_SEPARATOR . $file;
    if (is_file($legacyPath) && !is_link($legacyPath) && is_readable($legacyPath)) return $legacyPath;

    // Older revisions could change display fields without moving the PDF.
    // Match the stored random filename only within the private procedure directory.
    $patternRoot = addcslashes(str_replace('\\', '/', $root), '*?[]');
    $matches = [];
    foreach (glob($patternRoot . '/*/*/*/' . $file) ?: [] as $candidate) {
        if (is_link($candidate) || !is_file($candidate) || !is_readable($candidate)) continue;
        $resolved = realpath($candidate);
        if ($resolved !== false && str_starts_with($resolved, $root . DIRECTORY_SEPARATOR)) {
            $matches[$resolved] = true;
        }
    }
    return count($matches) === 1 ? array_key_first($matches) : '';
}

function findProcedureAttachment(array $procedure): string {
    $activeDirectory = procedureDirectory();
    $path = storedProcedurePdfPath($activeDirectory, $procedure);
    if ($path !== '') return $path;

    $diskDirectory = (string)getenv('PM_PROCEDURE_DISK_DIR');
    $webRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $legacyDirectory = $webRoot !== false
        ? dirname($webRoot).DIRECTORY_SEPARATOR.'pm_procedures_'.substr(hash('sha256', __DIR__), 0, 12)
        : '';
    $directories = array_unique([$diskDirectory, $legacyDirectory]);
    $matches = [];
    foreach ($directories as $directory) {
        if ($directory === '') continue;
        $resolved = procedureDirectory(false, $directory);
        if ($resolved === '' || $resolved === $activeDirectory) continue;
        $candidate = storedProcedurePdfPath($resolved, $procedure);
        if ($candidate !== '') $matches[$candidate] = true;
    }
    return count($matches) === 1 ? array_key_first($matches) : '';
}

function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function weekDate(int $year, int $week): string {
    return (new DateTimeImmutable())->setISODate($year, $week)->format('M d');
}
function weekDateISO(int $year, int $week): string {
    return (new DateTimeImmutable())->setISODate($year, $week)->format('Y-m-d');
}
function frequencyName(string $f): string {
    return ['W'=>'Weekly','M'=>'Monthly','Q'=>'Quarterly','H'=>'Semi-annual','A'=>'Annual'][$f] ?? 'Not scheduled';
}
function frequencyCode(string $f): string { return $f; }
function setFlash(string $message): void { $_SESSION['flash']=$message; }
function findUser(array $data, int $userId): ?array {
    foreach (($data['users']??[]) as $user) if ((int)$user['id']===$userId) return $user;
    return null;
}
function submittedUserStations(): ?array {
    $submitted = $_POST['stations'] ?? [];
    if (!is_array($submitted)) return null;
    foreach ($submitted as $station) {
        if (!in_array($station, USER_STATIONS, true)) return null;
    }
    return array_values(array_intersect(USER_STATIONS, $submitted));
}
function renderUserStationChoices(array $selected = []): void {
    ?>
    <fieldset class="user-stations full">
        <legend>Station</legend>
        <?php foreach (USER_STATIONS as $station): ?>
            <label><input type="checkbox" name="stations[]" value="<?=e($station)?>" <?=in_array($station, $selected, true) ? 'checked' : ''?>> <?=e($station)?></label>
        <?php endforeach; ?>
    </fieldset>
    <?php
}
function isApprovedAdministrator(array $user): bool {
    return ($user['status'] ?? '') === 'approved'
        && ($user['role'] ?? '') === 'admin'
        && ($user['designation'] ?? '') === 'Administrator';
}

function isStationEngineer(array $user): bool {
    return ($user['status'] ?? '') === 'approved'
        && ($user['role'] ?? '') !== 'qa'
        && ($user['designation'] ?? '') === 'Engineer';
}

function engineerStationScope(array $data, array $stations): array {
    $stations = array_intersect(USER_STATIONS, array_filter($stations, 'is_string'));
    $scope = ['aux'=>[], 'codes'=>[], 'equipment'=>[], 'models'=>[], 'sharedModels'=>[], 'templates'=>[], 'procedures'=>[]];
    $blockedCodes = [];
    $procedureModels = $procedureModelsOutsideScope = [];
    foreach ($data['aux_information'] as $row) {
        $values = normalizeAuxInformationRow($row['values'] ?? []);
        $code = normalizedMachineId($values[0]);
        if (!in_array(strtoupper($values[5]), $stations, true)) {
            if ($code !== '') $blockedCodes[$code] = true;
        } elseif ($code !== '') {
            $scope['codes'][$code] = true;
        }
    }
    $scope['codes'] = array_diff_key($scope['codes'], $blockedCodes);
    foreach ($data['aux_information'] as $row) {
        $values = normalizeAuxInformationRow($row['values'] ?? []);
        $code = normalizedMachineId($values[0]);
        $allowed = in_array(strtoupper($values[5]), $stations, true)
            && ($code === '' || isset($scope['codes'][$code]));
        if ($allowed) $scope['aux'][(int)$row['id']] = $values;
        $procedureModel = procedureModelKey($values[7]);
        if ($procedureModel !== '') {
            if ($allowed) $procedureModels[$procedureModel] = true;
            else $procedureModelsOutsideScope[$procedureModel] = true;
        }
        if ($values[7] !== '') $scope[$allowed ? 'models' : 'sharedModels'][strtolower($values[7])] = true;
    }
    foreach ($data['equipment'] as $machine) {
        $code = normalizedMachineId($machine['code']);
        $allowed = isset($scope['codes'][$code]);
        if ($allowed) $scope['equipment'][(int)$machine['id']] = $machine['code'];
        $template = findChecklistTemplate($data, $code);
        if ($template) $scope[$allowed ? 'models' : 'sharedModels'][strtolower(trim($template['model_number']))] = true;
    }
    foreach ($data['checklist_templates'] as $template) {
        $model = strtolower(trim($template['model_number']));
        if (isset($scope['models'][$model])) $scope['templates'][(int)$template['id']] = $model;
    }
    $scope['editable_procedure_models'] = array_diff_key($procedureModels, $procedureModelsOutsideScope);
    foreach ($data['procedures'] ?? [] as $id => $procedure) {
        if (isset($procedureModels[procedureModelKey((string)($procedure['model'] ?? ''))])) {
            $scope['procedures'][$id] = true;
        }
    }
    return $scope;
}

function requireEngineerAccess(bool $allowed): void {
    if (!$allowed) {
        http_response_code(403);
        exit('This action requires access to the assigned station.');
    }
}

function auditAction(array &$data, ?array $user, string $action, string $details): void {
    $data['audit_logs'][]=['timestamp'=>date('c'),'user_id'=>$user['id']??null,'employee_no'=>$user['employee_no']??'SYSTEM','name'=>$user['name']??'System','action'=>$action,'details'=>$details];
}
function saveEnrollmentPhoto(string $field='photo'): array {
    if (!isset($_FILES[$field]) || ($_FILES[$field]['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE) return ['', ''];
    if (($_FILES[$field]['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK) return ['', 'The photo could not be uploaded. Please try again or add it later from My Profile.'];
    $file=$_FILES[$field];
    if (($file['size']??0)>2*1024*1024) return ['', 'Photo must not exceed 2 MB.'];
    if (!is_uploaded_file((string)$file['tmp_name'])) return ['', 'Invalid photo upload.'];
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file((string)$file['tmp_name']);
    $extensions=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
    if (!isset($extensions[$mime]) || @getimagesize((string)$file['tmp_name'])===false) return ['', 'Upload a valid JPG, PNG, or WebP photo.'];
    if (!is_dir(USER_PHOTO_DIR) && !mkdir(USER_PHOTO_DIR,0755,true)) return ['', 'The photo folder could not be created.'];
    $filename=bin2hex(random_bytes(16)).'.'.$extensions[$mime]; $target=USER_PHOTO_DIR.'/'.$filename;
    if (!move_uploaded_file((string)$file['tmp_name'],$target)) return ['', 'The personnel photo could not be saved.'];
    return ['pm_user_photos/'.$filename, ''];
}

// Serialize the JSON read/modify/write cycle (local JSON mode only; PostgreSQL uses revision checks).
if (!pm_db_enabled()) {
    $dataLock = fopen(DATA_FILE . '.lock', 'c');
    if (!$dataLock || !flock($dataLock, LOCK_EX)) {
        throw new RuntimeException('Cannot lock the PM data for this request.');
    }
}
$data = loadData();
// Apply the latest approved Excel calendar without replacing users, logs,
// approvals, photos, checklists, auxiliary information or equipment IDs.
if (($data['schedule_reference_revision']??'')!==SCHEDULE_REFERENCE_REVISION) {
    $scheduleByCode=[]; $scheduleByName=[];
    foreach (sourceRows() as $referenceRow) {
        $referenceSchedule=normalizePattern((string)$referenceRow[2]);
        $scheduleByCode[normalizedMachineId((string)$referenceRow[1])]=$referenceSchedule;
        $scheduleByName[equipmentKey((string)$referenceRow[0])]=$referenceSchedule;
    }
    foreach ($data['equipment'] as &$scheduledEquipment) {
        $codeKey=normalizedMachineId((string)($scheduledEquipment['code']??''));
        $nameKey=equipmentKey((string)($scheduledEquipment['name']??''));
        $referenceSchedule=$scheduleByCode[$codeKey]??$scheduleByName[$nameKey]??null;
        if (!is_array($referenceSchedule)) continue;
        $scheduledEquipment['schedule']=$referenceSchedule;
        $scheduledEquipment['due_dates']=array_pad(array_slice($scheduledEquipment['due_dates']??[],0,52),52,'');
        foreach ($referenceSchedule as $referenceIndex=>$referenceFrequency) {
            if ($referenceFrequency==='') continue;
            if (($scheduledEquipment['due_dates'][$referenceIndex]??'')==='') {
                $scheduledEquipment['due_dates'][$referenceIndex]=(new DateTimeImmutable())->setISODate((int)$data['year'],$referenceIndex+1)->modify('+5 days')->format('Y-m-d');
            } else {
                $scheduledEquipment['due_dates'][$referenceIndex]=advanceToPreviousScheduleDay(new DateTimeImmutable((string)$scheduledEquipment['due_dates'][$referenceIndex]))->format('Y-m-d');
            }
        }
        $scheduledEquipment['schedule_mode']='reference_calendar';
    }
    unset($scheduledEquipment);
    $data['schedule_reference_revision']=SCHEDULE_REFERENCE_REVISION;
    saveData($data);
}
// Compatibility for data files created by earlier versions.
$fixedDueDates=plannedDueDates(); $fixedFrequencies=plannedFrequencies(); $scheduleRulesUpdated=false;
foreach ($data['equipment'] as &$existingEquipment) {
    $equipmentCode=(string)($existingEquipment['code']??'');
    if (empty($existingEquipment['planned_due_date']) && isset($fixedDueDates[$equipmentCode])) $existingEquipment['planned_due_date']=$fixedDueDates[$equipmentCode];
    if (empty($existingEquipment['planned_frequency']) && isset($fixedFrequencies[$equipmentCode])) $existingEquipment['planned_frequency']=$fixedFrequencies[$equipmentCode];
    if (!isset($existingEquipment['planned_frequencies']) || !is_array($existingEquipment['planned_frequencies'])) $existingEquipment['planned_frequencies']=!empty($existingEquipment['planned_frequency'])?[(string)$existingEquipment['planned_frequency']]:[];
    if (!isset($existingEquipment['due_dates']) || !is_array($existingEquipment['due_dates'])) {
        $existingEquipment['due_dates']=array_fill(0,52,'');
    } else {
        $existingEquipment['due_dates']=array_pad(array_slice($existingEquipment['due_dates'],0,calendarWeekCount(APP_YEAR)),calendarWeekCount(APP_YEAR),'');
    }
    if (($existingEquipment['schedule_mode']??'')==='enrollment_combined' && (int)($existingEquipment['schedule_rule_version']??0)<2) {
        $startDate=(string)($existingEquipment['enrolled_on']??$existingEquipment['planned_due_date']??'');
        $frequencies=array_values(array_intersect(['W','M','Q','H','A'],$existingEquipment['planned_frequencies']??[]));
        if ($startDate!=='' && $frequencies) {
            $regenerated=scheduleFromEnrollmentDate($startDate,$frequencies,(int)$data['year']);
            $existingEquipment['schedule']=$regenerated['schedule']; $existingEquipment['due_dates']=$regenerated['due_dates'];
            $existingEquipment['schedule_rule_version']=2; $scheduleRulesUpdated=true;
        }
    }
}
unset($existingEquipment);
if ($scheduleRulesUpdated) saveData($data);

// RCD-001 follows only the approved Quarterly and Half-yearly calendar.
// Migrate older saved files that still carry the former Weekly fallback.
if (($data['rcd_frequency_revision']??'')!==RCD_FREQUENCY_REVISION) {
    foreach ($data['equipment'] as &$rcdEquipment) {
        if (normalizedMachineId((string)($rcdEquipment['code']??''))!=='RCD-001') continue;
        $rcdEquipment['planned_frequency']='Q';
        $rcdEquipment['planned_frequencies']=['Q','H'];
        $rcdEquipment['schedule']=normalizePattern('-----------Q-----------H-----------Q-----------H----');
        $rcdEquipment['schedule_mode']='reference_calendar';
    }
    unset($rcdEquipment);
    $data['rcd_frequency_revision']=RCD_FREQUENCY_REVISION;
    saveData($data);
}

// One-time baseline: PMs already completed and documented using paper records.
if (($data['paper_records_completed_through'] ?? '') !== PAPER_RECORDS_COMPLETED_THROUGH) {
    $baselineDate=new DateTimeImmutable(PAPER_RECORDS_COMPLETED_THROUGH);
    $baselineYear=(int)$baselineDate->format('o');
    $baselineWeek=(int)$baselineDate->format('W');
    // Reopen any later week previously closed only by the automatic paper migration.
    $data['logs']=array_values(array_filter(($data['logs']??[]),function($log) use($baselineYear,$baselineWeek) {
        $isPaperMigration=($log['work_order']??'')==='Paper record migration';
        $year=(int)($log['year']??0); $week=(int)($log['week']??0);
        $afterBaseline=$year>$baselineYear || ($year===$baselineYear && $week>$baselineWeek);
        return !($isPaperMigration && $afterBaseline);
    }));
    $logged=[];
    foreach (($data['logs']??[]) as $log) $logged[$log['equipment_id'].'-'.$log['week'].'-'.$log['year']]=true;
    foreach ($data['equipment'] as $eq) foreach ($eq['schedule'] as $index=>$frequency) {
        $week=$index+1; $year=(int)$data['year']; $key=$eq['id'].'-'.$week.'-'.$year;
        if ($frequency!=='' && ($year<$baselineYear || ($year===$baselineYear && $week<=$baselineWeek)) && !isset($logged[$key])) {
            $data['logs'][]=['equipment_id'=>$eq['id'],'week'=>$week,'year'=>$year,'completed_on'=>PAPER_RECORDS_COMPLETED_THROUGH,'technician'=>'Existing paper PM records','work_order'=>'Paper record migration','remarks'=>'Completed before electronic PM monitoring started.','created_at'=>date('c')];
        }
    }
    $data['paper_records_completed_through']=PAPER_RECORDS_COMPLETED_THROUGH;
    saveData($data);
}

// First-run administrator account and security data.
$securityChanged=false;
if (!isset($data['aux_headers']) || !is_array($data['aux_headers']) || !isset($data['aux_information']) || !is_array($data['aux_information'])) {
    $data['aux_headers']=auxInformationHeaders(); $data['aux_information']=[];
    foreach (auxInformationSource() as $i=>$row) $data['aux_information'][]=['id'=>$i+1,'values'=>normalizeAuxInformationRow($row)];
    $data['next_aux_id']=count($data['aux_information'])+1; $securityChanged=true;
}
if (in_array('Machine Type',$data['aux_headers'],true) || count($data['aux_headers'])!==9) {
    foreach ($data['aux_information'] as &$auxMigrationRow) $auxMigrationRow['values']=normalizeAuxInformationRow(is_array($auxMigrationRow['values']??null)?$auxMigrationRow['values']:[]);
    unset($auxMigrationRow); $data['aux_headers']=auxInformationHeaders(); $securityChanged=true;
}
if (!isset($data['next_aux_id'])) { $data['next_aux_id']=1+max(array_map(fn($row)=>(int)($row['id']??0),$data['aux_information'])); $securityChanged=true; }
if (!isset($data['checklist_templates']) || !is_array($data['checklist_templates'])) { $data['checklist_templates']=initialChecklistTemplates(); $data['next_checklist_template_id']=2; $data['next_checklist_item_id']=29; $securityChanged=true; }
foreach ($data['checklist_templates'] as &$checklistMigration) if (!isset($checklistMigration['model_number'])) { $checklistMigration['model_number']=modelNumberForMachineId($data,(string)($checklistMigration['machine_id']??'')); if ($checklistMigration['model_number']==='' && strcasecmp((string)($checklistMigration['machine_id']??''),'PLV-001')===0) $checklistMigration['model_number']='VSP-88D PRO1 NEO'; unset($checklistMigration['machine_id'],$checklistMigration['machine_name']); $securityChanged=true; }
unset($checklistMigration);
if (!isset($data['next_checklist_template_id'])) { $data['next_checklist_template_id']=1+max(array_map(fn($row)=>(int)($row['id']??0),$data['checklist_templates'])); $securityChanged=true; }
if (!isset($data['next_checklist_item_id'])) { $maxItemId=0; foreach ($data['checklist_templates'] as $template) foreach (($template['items']??[]) as $item) $maxItemId=max($maxItemId,(int)($item['id']??0)); $data['next_checklist_item_id']=$maxItemId+1; $securityChanged=true; }
// Correct the original DBA-003 Equipment / Aux Information ID so every DBA machine resolves to model AD838.
foreach ($data['aux_information'] as &$auxDbaMigration) {
    $auxValues=normalizeAuxInformationRow($auxDbaMigration['values']??[]);
    if (normalizedMachineId($auxValues[0])==='BDA-003') { $auxValues[0]='DBA-003'; $auxDbaMigration['values']=$auxValues; $securityChanged=true; }
}
unset($auxDbaMigration,$auxValues);
// Align the Flux Cleaner ID with its checklist and Equipment / Aux Information record.
foreach ($data['equipment'] as &$equipmentCodeMigration) {
    if (normalizedMachineId((string)($equipmentCodeMigration['code']??''))==='FCA-001') { $equipmentCodeMigration['code']='FCG-001'; $securityChanged=true; }
}
unset($equipmentCodeMigration);
if (!findChecklistTemplateByModel($data,'POWER-C PLUS')) {
    $powerCItems=[];
    foreach (powerCPlusChecklistItems() as $row) $powerCItems[]=['id'=>$data['next_checklist_item_id']++,'check_item'=>$row['item'],'frequencies'=>$row['levels']];
    $data['checklist_templates'][]=['id'=>$data['next_checklist_template_id']++,'model_number'=>'POWER-C PLUS','items'=>$powerCItems];
    $securityChanged=true;
}
if (!findChecklistTemplateByModel($data,'POWERNEXX')) {
    $powerNexxItems=[];
    foreach (powerNexxChecklistItems() as $row) $powerNexxItems[]=['id'=>$data['next_checklist_item_id']++,'check_item'=>$row['item'],'frequencies'=>$row['levels']];
    $data['checklist_templates'][]=['id'=>$data['next_checklist_template_id']++,'model_number'=>'POWERNEXX','items'=>$powerNexxItems];
    $securityChanged=true;
}
if ((int)($data['checklist_schema_version']??0)<2) {
    foreach ($data['checklist_templates'] as &$template) {
        if (strcasecmp((string)($template['model_number']??''),'VSP-88D PRO1 NEO')===0) {
            $replacement=[]; foreach (powerCPlusChecklistItems() as $row) $replacement[]=['id'=>$data['next_checklist_item_id']++,'check_item'=>$row['item'],'frequencies'=>$row['levels']]; $template['items']=$replacement;
        } else foreach (($template['items']??[]) as &$item) unset($item['instruction']);
        unset($item);
    }
    unset($template);
    foreach (($data['logs']??[]) as &$historicalLog) foreach (($historicalLog['checklist']??[]) as &$historicalItem) unset($historicalItem['instruction']);
    unset($historicalItem,$historicalLog); $data['checklist_schema_version']=2; $securityChanged=true;
}
if ((int)($data['checklist_schema_version']??0)<3) {
    foreach ($data['checklist_templates'] as &$template) {
        if (in_array(strtoupper(trim((string)($template['model_number']??''))),['VSP-88D','VSP-88D PRO1','VSP-88D PRO1 NEO'],true)) {
            $replacement=[];
            foreach (plvChecklistItems() as $row) $replacement[]=['id'=>$data['next_checklist_item_id']++,'check_item'=>$row['item'],'frequencies'=>$row['levels']];
            $template['items']=$replacement;
        }
    }
    unset($template); $data['checklist_schema_version']=3; $securityChanged=true;
}
if ((int)($data['checklist_schema_version']??0)<4) {
    $ad838TemplateIndex=null;
    foreach ($data['checklist_templates'] as $templateIndex=>$template) {
        if (strcasecmp(trim((string)($template['model_number']??'')),'AD838')===0) { $ad838TemplateIndex=$templateIndex; break; }
    }
    $ad838Items=[];
    foreach (ad838ChecklistItems() as $row) $ad838Items[]=['id'=>$data['next_checklist_item_id']++,'check_item'=>$row['item'],'frequencies'=>$row['levels']];
    if ($ad838TemplateIndex===null) $data['checklist_templates'][]=['id'=>$data['next_checklist_template_id']++,'model_number'=>'AD838','items'=>$ad838Items];
    else $data['checklist_templates'][$ad838TemplateIndex]['items']=$ad838Items;
    $data['checklist_schema_version']=4; $securityChanged=true;
}
if ((int)($data['checklist_schema_version']??0)<5) {
    $attachedChecklistSets=[
        'SC700'=>fcgSc700ChecklistItems(),
        'VSP-88D PRO1 NEO'=>array_values(plvChecklistItems()),
        'R0832'=>roaR0832ChecklistItems(),
        'RAD-2000m/12'=>uvlRad2000ChecklistItems(),
        'NEL MSA840VIII'=>wmnNelMsa840ChecklistItems(),
        'DWR1722'=>wrdDwr1722ChecklistItems(),
        'DFD6362'=>wsdDfd6362ChecklistItems(),
    ];
    foreach ($attachedChecklistSets as $modelNumber=>$sourceItems) {
        $templateIndex=null;
        foreach ($data['checklist_templates'] as $index=>$template) if (strcasecmp(trim((string)($template['model_number']??'')),$modelNumber)===0) { $templateIndex=$index; break; }
        $replacement=[];
        foreach ($sourceItems as $row) $replacement[]=['id'=>$data['next_checklist_item_id']++,'check_item'=>$row['item'],'frequencies'=>$row['levels']];
        if ($templateIndex===null) $data['checklist_templates'][]=['id'=>$data['next_checklist_template_id']++,'model_number'=>$modelNumber,'items'=>$replacement];
        else $data['checklist_templates'][$templateIndex]['items']=$replacement;
    }
    $data['checklist_schema_version']=5; $securityChanged=true;
}
if ((int)($data['checklist_schema_version']??0)<6) {
    $rcdTemplateIndex=null;
    foreach ($data['checklist_templates'] as $index=>$template) {
        if (strcasecmp(trim((string)($template['model_number']??'')),'DFD6240')===0) { $rcdTemplateIndex=$index; break; }
    }
    $rcdItems=[];
    foreach (rcdDfd6240ChecklistItems() as $row) $rcdItems[]=['id'=>$data['next_checklist_item_id']++,'check_item'=>$row['item'],'frequencies'=>$row['levels']];
    if ($rcdTemplateIndex===null) $data['checklist_templates'][]=['id'=>$data['next_checklist_template_id']++,'model_number'=>'DFD6240','items'=>$rcdItems];
    else $data['checklist_templates'][$rcdTemplateIndex]['items']=$rcdItems;
    $data['checklist_schema_version']=6; $securityChanged=true;
}
if (!isset($data['users']) || !is_array($data['users']) || $data['users']===[]) {
    $data['users']=[['id'=>1,'name'=>'System Administrator','employee_no'=>'ADMIN','designation'=>'Administrator','password_hash'=>password_hash('Admin@123',PASSWORD_DEFAULT),'status'=>'approved','role'=>'admin','created_at'=>date('c'),'approved_at'=>date('c'),'approved_by'=>'SYSTEM']];
    $data['next_user_id']=2; $securityChanged=true;
}
if (!isset($data['next_user_id'])) { $data['next_user_id']=1+max(array_map(fn($user)=>(int)$user['id'],$data['users'])); $securityChanged=true; }
foreach ($data['users'] as &$securityUser) if (!isset($securityUser['email'])) { $securityUser['email']=''; $securityChanged=true; }
unset($securityUser);
foreach ($data['users'] as &$securityUser) if (!isset($securityUser['email_notifications'])) { $securityUser['email_notifications']=false; $securityChanged=true; }
unset($securityUser);
// Keep personnel names compatible with older enrollment records that may
// have used full_name, username or user_name instead of name.
foreach ($data['users'] as &$securityUser) {
    $storedName=trim((string)($securityUser['name']??''));
    if ($storedName==='') {
        foreach (['full_name','username','user_name'] as $legacyNameField) {
            $legacyName=trim((string)($securityUser[$legacyNameField]??''));
            if ($legacyName!=='') { $storedName=$legacyName; break; }
        }
    }
    if ($storedName!=='' && (string)($securityUser['name']??'')!==$storedName) { $securityUser['name']=$storedName; $securityChanged=true; }
    if ((string)($securityUser['full_name']??'')!==$storedName) { $securityUser['full_name']=$storedName; $securityChanged=true; }
}
unset($securityUser);
if (!isset($data['audit_logs']) || !is_array($data['audit_logs'])) { $data['audit_logs']=[]; $securityChanged=true; }
if ((int)($data['checklist_schema_version'] ?? 0) < 7) {
    foreach ($data['checklist_templates'] as &$template) {
        if (strcasecmp(trim($template['model_number']), 'ESEC2100hsi') !== 0 || !isset($template['items'])) continue;
        foreach ($template['items'] as &$item) {
            $item['check_item'] = preg_replace('/\h+\(Ref\.\h+[^)]+\)/i', '', $item['check_item']);
        }
        unset($item);
    }
    unset($template);
    $data['checklist_schema_version'] = 7;
    $securityChanged = true;
}
if ((int)($data['checklist_schema_version'] ?? 0) < 9) {
    $sourceChecklists = [
        'RAD-2000m/12' => uvlRad2000ChecklistItems(),
        'DCI-336-KY-F4T' => ovbBlueMChecklistItems(),
    ];
    foreach ($sourceChecklists as $model => $sourceItems) {
        $templateIndex = null;
        foreach ($data['checklist_templates'] as $index => $template) {
            if (strcasecmp(trim($template['model_number']), $model) === 0) {
                $templateIndex = $index;
                break;
            }
        }
        if ($templateIndex === null) {
            $data['checklist_templates'][] = ['id'=>$data['next_checklist_template_id']++, 'model_number'=>$model, 'items'=>[]];
            $templateIndex = array_key_last($data['checklist_templates']);
        }
        $items =& $data['checklist_templates'][$templateIndex]['items'];
        $existingItems = array_change_key_case(array_column($items, 'id', 'check_item'), CASE_LOWER);
        if ($model === 'RAD-2000m/12') {
            $previousNames = [
                'uv lamp calibration(change the lamp after 1000h)' => 'uv lamp calibration and lamp replacement after 1,000 hours',
                'esd ground wire' => 'esd ground-wire inspection',
            ];
            foreach ($previousNames as $currentName => $previousName) {
                if (!isset($existingItems[$currentName]) && isset($existingItems[$previousName])) {
                    $existingItems[$currentName] = $existingItems[$previousName];
                }
            }
        }
        foreach ($sourceItems as $row) {
            $key = strtolower($row['item']);
            if (isset($existingItems[$key])) {
                foreach ($items as &$item) {
                    if ($item['id'] === $existingItems[$key]) {
                        $item['check_item'] = $row['item'];
                        $item['frequencies'] = $row['levels'];
                        break;
                    }
                }
                unset($item);
                continue;
            }
            $items[] = ['id'=>$data['next_checklist_item_id']++, 'check_item'=>$row['item'], 'frequencies'=>$row['levels']];
        }
        unset($items);
    }
    $data['checklist_schema_version'] = 9;
    $securityChanged = true;
}
if ($securityChanged) saveData($data);
$currentUser=isset($_SESSION['user_id']) ? findUser($data,(int)$_SESSION['user_id']) : null;
if ($currentUser && ($currentUser['status']??'')!=='approved') { unset($_SESSION['user_id']); $currentUser=null; }

importPmCalendar($data);
importBesiPm2027($data);
importBesiPm2027($data, true);
importIntegratedLine2027($data);
importHellerPm2027($data);
importAdditionalMachines2027($data);

// Scheduled and manual reminders use the same loaded calendar and completion records.
if (PHP_SAPI === 'cli' && getenv('PM_RUN_REMINDERS') === '1') {
    $runDate=date('Y-m-d');
    if (($data['last_successful_reminder_date']??'')===$runDate) exit(0);

    $cronResult=sendDueEmailNotifications($data);
    if ($cronResult['sent']>0 || $cronResult['failed']>0) {
        $data['audit_logs'][]=['timestamp'=>date('c'),'user_id'=>null,'employee_no'=>'SYSTEM','name'=>'System','action'=>'SCHEDULED_PM_REMINDERS','details'=>'Items: '.$cronResult['due'].', emails accepted: '.$cronResult['sent'].', failed: '.$cronResult['failed'].'.'];
    }
    if ($cronResult['failed']===0) $data['last_successful_reminder_date']=$runDate;
    saveData($data);
    echo 'PM reminder run ('.date('c').'): items='.$cronResult['due'].', emails_accepted='.$cronResult['sent'].', failed='.$cronResult['failed'].PHP_EOL;
    exit($cronResult['failed']>0 ? 1 : 0);
}

// Machine REST API: read-only, token-protected JSON endpoints.
if (isset($_GET['api']) || preg_match('~/api/machines(?:/|$)~', (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? ''))) {
    serveMachineApi($data);
}
$currentIsoYear = (int)date('o');
$defaultCalendarYear = $currentIsoYear >= 2027 ? 2027 : 2026;
$requestedCalendarYear = (int)($_GET['year'] ?? $defaultCalendarYear);
$calendarYear = in_array($requestedCalendarYear, PM_CALENDAR_YEARS, true) ? $requestedCalendarYear : $defaultCalendarYear;
$weekCount = calendarWeekCount($calendarYear);
$scheduleMonth = filter_var($_GET['month'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>12]]) ?: 0;
$manageScheduleUrl = '?view=manage&year='.$calendarYear.($scheduleMonth ? '&month='.$scheduleMonth : '');

$isQa = ($currentUser['role'] ?? '') === 'qa';
$isAdministrator = $currentUser !== null && isApprovedAdministrator($currentUser);
$isEngineer = $currentUser !== null && isStationEngineer($currentUser);
$canManageMachines = $isAdministrator || $isEngineer;
$isExecutive = ($currentUser['status'] ?? '') === 'approved'
    && ($currentUser['designation'] ?? '') === 'Executive / Managers';
$canViewMaintenanceLibrary = $canManageMachines || $isExecutive;
$engineerStations = $isEngineer
    ? array_intersect(USER_STATIONS, array_filter((array)($currentUser['stations'] ?? []), 'is_string'))
    : [];
$engineerScope = $isEngineer ? engineerStationScope($data, $engineerStations) : [];
$canSubmitPm = $currentUser !== null && !$isQa;
$_SESSION['pm_form_token'] ??= bin2hex(random_bytes(32));
$pmFormToken = $_SESSION['pm_form_token'];
$qaRuleLabels = ['callback'=>'Callback', 'on_schedule'=>'On Schedule', 'overdue'=>'Overdues'];
$qaRules = array_replace(
    ['callback'=>true, 'on_schedule'=>false, 'overdue'=>true],
    (array)($data['qa_approval_settings'] ?? [])
);

// Download the complete current application state. In PostgreSQL mode this
// exports the latest database state; in local mode it exports the live JSON file.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['download_json'])) {
    if (!$isAdministrator) {
        http_response_code(403);
        exit('Administrator access is required to download the application backup.');
    }
    $backupJson = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $backupName = 'pm_schedule_backup_' . date('Y-m-d_His') . '.json';
    if (isset($dataLock) && is_resource($dataLock)) { flock($dataLock, LOCK_UN); fclose($dataLock); }
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('Content-Disposition: attachment; filename="' . $backupName . '"');
    header('Content-Length: ' . strlen($backupJson));
    echo $backupJson;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['export_procedure_pdfs'])) {
    if (!$currentUser || !$canManageMachines) { http_response_code(403); exit('Administrator access required.'); }
    if (!class_exists(ZipArchive::class)) { http_response_code(500); exit('ZIP support is unavailable on this server.'); }
    $temporaryZip = tempnam(sys_get_temp_dir(), 'pm-procedures-');
    if ($temporaryZip === false) { http_response_code(500); exit('Could not prepare the PDF export.'); }
    $zip = new ZipArchive();
    if ($zip->open($temporaryZip, ZipArchive::OVERWRITE) !== true) { @unlink($temporaryZip); http_response_code(500); exit('Could not create the PDF export.'); }
    $added = 0;
    foreach (($data['procedures'] ?? []) as $procedureId => $procedure) {
        if ($isEngineer && !isset($engineerScope['procedures'][$procedureId])) continue;
        $pdfBytes = null;
        $storageKey = (string)($procedure['storage_key'] ?? '');
        if ($storageKey !== '') $pdfBytes = readProcedurePdfFromR2($storageKey);
        if ($pdfBytes === null) {
            $localPath = findProcedureAttachment($procedure);
            if ($localPath !== '') $pdfBytes = @file_get_contents($localPath);
        }
        if (!is_string($pdfBytes) || $pdfBytes === '') continue;
        $baseName = trim((string)preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)($procedure['title'] ?? 'Procedure')), '-');
        if ($baseName === '') $baseName = 'Procedure';
        $zipName = sprintf('%04d_%s.pdf', ++$added, substr($baseName, 0, 100));
        $zip->addFromString($zipName, $pdfBytes);
    }
    $zip->close();
    if ($added === 0) { @unlink($temporaryZip); http_response_code(404); exit('No procedure PDFs were found to export.'); }
    $downloadName = 'PM_Procedure_PDFs_' . date('Ymd_His') . '.zip';
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('Content-Length: ' . filesize($temporaryZip));
    header('Cache-Control: private, no-store');
    readfile($temporaryZip);
    @unlink($temporaryZip);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['manual_pdf'])) {
    if (!$currentUser) { http_response_code(403); exit('Approved login required.'); }
    $id = is_string($_GET['manual_pdf']) ? $_GET['manual_pdf'] : '';
    $manual = $data['user_manuals'][$id] ?? null;
    if (!$manual) { http_response_code(404); exit('User manual not found.'); }
    if (isset($dataLock) && is_resource($dataLock)) { flock($dataLock, LOCK_UN); fclose($dataLock); }
    session_write_close();
    $pdf = readProcedurePdfFromR2($manual['storage_key'], 'user-manuals');
    if ($pdf === null || $pdf === '') { http_response_code(404); exit('The manual PDF is unavailable. Contact Equipment Engineering.'); }
    $name = trim((string)preg_replace('/[^A-Za-z0-9_-]+/', '-', $manual['title']), '-');
    $name = ($name !== '' ? substr($name, 0, 100) : 'User-Manual').'.pdf';
    $disposition = ($_GET['download'] ?? '') === '1' ? 'attachment' : 'inline';
    header('Content-Type: application/pdf');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Content-Disposition: '.$disposition.'; filename="'.$name.'"');
    header('Content-Length: '.strlen($pdf));
    echo $pdf;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['procedure_pdf'])) {
    if (!$currentUser) { http_response_code(403); exit('Approved login required.'); }
    $id = (string)$_GET['procedure_pdf'];
    $procedure = $data['procedures'][$id] ?? null;
    if ($isEngineer) requireEngineerAccess(isset($engineerScope['procedures'][$id]));
    $remoteKey = (string)($procedure['storage_key'] ?? '');
    $remotePdf = $remoteKey !== '' ? readProcedurePdfFromR2($remoteKey) : null;
    $path = ($remoteKey === '' || $remotePdf === null) ? ($procedure ? findProcedureAttachment($procedure) : '') : '';
    $stream = $path !== '' ? @fopen($path, 'rb') : false;
    if ($remotePdf === null && !$stream) { http_response_code(404); exit('Procedure PDF could not be found.'); }
    $name = trim((string)preg_replace('/[^A-Za-z0-9_-]+/', '-', $procedure['title']), '-');
    $name = ($name !== '' ? substr($name, 0, 100) : 'Procedure').'.pdf';
    $disposition = ($_GET['download'] ?? '') === '1' ? 'attachment' : 'inline';
    header('Content-Type: application/pdf');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Content-Disposition: '.$disposition.'; filename="'.$name.'"');
    if (isset($dataLock) && is_resource($dataLock)) { flock($dataLock, LOCK_UN); fclose($dataLock); }
    session_write_close();
    if ($remotePdf !== null) {
        header('Content-Length: ' . strlen($remotePdf));
        echo $remotePdf;
    } else {
        fpassthru($stream);
        fclose($stream);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $submittedToken = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($submittedToken) || $submittedToken === '' || !hash_equals((string)$_SESSION['csrf_token'], $submittedToken)) {
        if ($action === 'login') {
            setFlash('Your sign-in form expired. Please enter your Employee No. and password again.');
            header('Location: '.$_SERVER['PHP_SELF'], true, 303);
            exit;
        }
        http_response_code(403);
        exit('Request rejected: invalid security token. Refresh the page and try again.');
    }
    if ($action === 'login') {
        $employeeNo=strtoupper(trim((string)($_POST['employee_no']??''))); $password=(string)($_POST['password']??''); $matched=null;
        foreach ($data['users'] as $user) if (strtoupper((string)$user['employee_no'])===$employeeNo) { $matched=$user; break; }
        if (!$matched || !password_verify($password,(string)$matched['password_hash'])) setFlash('Incorrect Employee No. or password.');
        elseif (($matched['status']??'')==='pending') setFlash('Your account is still waiting for Administrator approval.');
        elseif (($matched['status']??'')!=='approved') setFlash('This account is not authorized to log in.');
        else { session_regenerate_id(true); $_SESSION['user_id']=$matched['id']; auditAction($data,$matched,'LOGIN','User logged in.'); saveData($data); setFlash('Welcome, '.$matched['name'].'.'); }
        header('Location: '.$_SERVER['PHP_SELF'], true, 303); exit;
    }
    if ($action === 'signup') {
        $stations = submittedUserStations();
        $name=trim((string)($_POST['full_name']??($_POST['name']??''))); $employeeNo=strtoupper(trim((string)($_POST['employee_no']??''))); $email=strtolower(trim((string)($_POST['email']??''))); $wantsNotifications=$email!=='' && isset($_POST['email_notifications']); $designation=(string)($_POST['designation']??''); $password=(string)($_POST['password']??''); $confirm=(string)($_POST['confirm_password']??'');
        $duplicate=false; foreach ($data['users'] as $user) if (strtoupper((string)$user['employee_no'])===$employeeNo) $duplicate=true;
        if ($name==='' || $employeeNo==='' || !in_array($designation,USER_DESIGNATIONS,true)) setFlash('Complete the required enrollment information: Name, Employee No., Designation, and Password.');
        elseif (!$stations) setFlash('Select at least one valid station.');
        elseif ($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL)) setFlash('Enter a valid email address or leave it blank and add it later from My Profile.');
        elseif ($duplicate) setFlash('That Employee No. is already registered.');
        elseif (strlen($password)<8) setFlash('Password must contain at least 8 characters.');
        elseif ($password!==$confirm) setFlash('Password confirmation does not match.');
        else {
            [$photoPath,$photoError]=saveEnrollmentPhoto();
            if ($photoError!=='') setFlash($photoError);
            else {
                $data['users'][]=['id'=>$data['next_user_id']++,'name'=>$name,'full_name'=>$name,'employee_no'=>$employeeNo,'email'=>$email,'email_notifications'=>$wantsNotifications,'designation'=>$designation,'stations'=>$stations,'photo'=>$photoPath,'password_hash'=>password_hash($password,PASSWORD_DEFAULT),'status'=>'pending','role'=>'user','created_at'=>date('c'),'approved_at'=>null,'approved_by'=>null];
                auditAction($data,null,'SIGNUP_REQUEST',$employeeNo.' - '.$name.' requested access as '.$designation.'.'); saveData($data); setFlash('Enrollment submitted. Please wait for Administrator approval before logging in.');
            }
        }
        header('Location: '.$_SERVER['PHP_SELF']); exit;
    }
    if ($action === 'logout') {
        if ($currentUser) { auditAction($data,$currentUser,'LOGOUT','User logged out.'); saveData($data); }
        session_destroy(); header('Location: '.$_SERVER['PHP_SELF']); exit;
    }
    $loginActions=['closeout_paper_pm','save_qa_rules','save_procedure','delete_procedure','save_manual','delete_manual','complete_pm','complete_callback','review_pm','callback_pm','set_frequency','save_equipment','delete_equipment','save_aux_information','delete_aux_information','create_checklist_template','delete_checklist_template','save_checklist_item','delete_checklist_item','reset_data','approve_user','reject_user','edit_user_account','delete_user_account','change_admin_password','update_profile','change_own_password','reset_user_password','send_due_email','send_test_email'];
    $adminActions=['closeout_paper_pm','save_qa_rules','save_procedure','delete_procedure','save_manual','delete_manual','set_frequency','save_equipment','delete_equipment','save_aux_information','delete_aux_information','create_checklist_template','delete_checklist_template','save_checklist_item','delete_checklist_item','reset_data','approve_user','reject_user','edit_user_account','delete_user_account','change_admin_password','reset_user_password','send_due_email','send_test_email'];
    if (in_array($action,$loginActions,true) && !$currentUser) {
        if ($action==='set_frequency') { http_response_code(401); header('Content-Type: application/json'); echo json_encode(['ok'=>false,'error'=>'Login required']); exit; }
        setFlash('Please log in with an approved account to perform this transaction.'); header('Location: '.$_SERVER['PHP_SELF']); exit;
    }
    $engineerActions = ['set_frequency', 'save_equipment', 'save_aux_information', 'save_procedure',
        'create_checklist_template', 'save_checklist_item', 'delete_checklist_item'];
    if ($isEngineer) {
        $id = (int)($_POST['id'] ?? 0);
        if (in_array($action, ['set_frequency', 'save_equipment', 'complete_pm'], true)) {
            requireEngineerAccess(isset($engineerScope['equipment'][$id]));
            if ($action === 'save_equipment') {
                requireEngineerAccess(trim((string)($_POST['code'] ?? '')) === $engineerScope['equipment'][$id]);
            }
        }
        if ($action === 'callback_pm') {
            $log = $data['logs'][(int)($_POST['record_index'] ?? -1)] ?? [];
            requireEngineerAccess(isset($engineerScope['equipment'][(int)($log['equipment_id'] ?? 0)]));
        }
        if ($action === 'complete_callback') {
            $review = $data['qa_reviews'][(string)($_POST['callback_key'] ?? '')] ?? [];
            requireEngineerAccess(isset($engineerScope['equipment'][(int)($review['log']['equipment_id'] ?? 0)]));
        }
        if ($action === 'save_aux_information' && $id !== 0) {
            requireEngineerAccess(isset($engineerScope['aux'][$id]));
            foreach ([0, 5, 7] as $fixedField) {
                requireEngineerAccess(trim((string)($_POST['values'][$fixedField] ?? '')) === $engineerScope['aux'][$id][$fixedField]);
            }
        }
        if ($action === 'save_procedure' && ($_POST['procedure_id'] ?? '') !== '') {
            requireEngineerAccess(isset($engineerScope['procedures'][(string)$_POST['procedure_id']]));
        }
        if (in_array($action, ['create_checklist_template', 'save_checklist_item', 'delete_checklist_item'], true)) {
            $model = $action === 'create_checklist_template'
                ? strtolower(trim((string)($_POST['model_number'] ?? '')))
                : ($engineerScope['templates'][(int)($_POST['template_id'] ?? 0)] ?? '');
            requireEngineerAccess(isset($engineerScope['models'][$model]) && !isset($engineerScope['sharedModels'][$model]));
        }
    }
    if (in_array($action,$adminActions,true) && !$isAdministrator
        && !($isEngineer && in_array($action,$engineerActions,true))) {
        if ($action==='set_frequency') { http_response_code(403); header('Content-Type: application/json'); echo json_encode(['ok'=>false,'error'=>'Administrator access required']); exit; }
        setFlash('Administrator access is required for this action.'); header('Location: '.$_SERVER['PHP_SELF']); exit;
    }
    if (in_array($action, ['complete_pm', 'complete_callback', 'callback_pm'], true) && !$canSubmitPm) {
        http_response_code(403);
        exit('QA accounts can review submitted PMs and callbacks. Maintenance submits the work.');
    }
    if ($action === 'closeout_paper_pm') {
        $month = filter_var($_POST['closeout_month'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range'=>1, 'max_range'=>11]]);
        $returnUrl = $_SERVER['PHP_SELF'].'?view=admin&year=2026&closeout_month='.($month ?: 1).'#paper-closeout';
        $selected = $_POST['closeout_items'] ?? null;
        $dates = $_POST['work_dates'] ?? null;
        if (!$month || !is_array($selected) || !$selected || !is_array($dates)
            || ($_POST['confirm_paper_pm'] ?? '') !== 'yes') {
            setFlash('Select the PMs and confirm that the signed paper records are available.');
            header('Location: '.$returnUrl, true, 303); exit;
        }

        $year = 2026;
        $monthPrefix = sprintf('%04d-%02d-', $year, $month);
        $machines = array_column($data['equipment'], null, 'id');
        $existing = [];
        foreach ($data['logs'] as $log) {
            if ((int)($log['year'] ?? APP_YEAR) === $year) {
                $existing[(int)$log['equipment_id'].'-'.(int)$log['week']] = true;
            }
        }

        $newLogs = [];
        foreach ($selected as $key) {
            if (!is_string($key) || !preg_match('/^([1-9][0-9]*)-([1-9][0-9]?)$/D', $key, $parts)) {
                setFlash('A selected PM is invalid. Reload the closeout page.');
                header('Location: '.$returnUrl, true, 303); exit;
            }
            [, $equipmentId, $week] = array_map('intval', $parts);
            if (isset($existing[$key]) || isset($newLogs[$key])) continue;

            $equipment = $machines[$equipmentId] ?? null;
            [$frequency, $dueDate] = $equipment && $week <= calendarWeekCount($year)
                ? pmScheduleOccurrence(calendarEquipment($equipment, $year), $year, $week)
                : ['', ''];
            $code = (string)($equipment['code'] ?? '');
            $workDate = is_string($dates[$key] ?? null) ? $dates[$key] : '';
            $parsedWorkDate = DateTimeImmutable::createFromFormat('!Y-m-d', $workDate);
            $review = $data['qa_reviews'][$year.'-'.$equipmentId.'-'.$week] ?? null;
            $template = findChecklistTemplate($data, $code);
            $items = array_column(array_filter($template['items'] ?? [], fn($item) =>
                checklistItemAppliesToFrequency($item['frequencies'] ?? [], $frequency)), 'check_item');
            if ($frequency === '' || !str_starts_with($dueDate, $monthPrefix) || $dueDate > date('Y-m-d')
                || ($month === 1 && ($week !== 4 || !in_array(normalizedMachineId($code), ['WRD-001','OVB-001'], true)))
                || !$parsedWorkDate || $parsedWorkDate->format('Y-m-d') !== $workDate || $workDate > date('Y-m-d')
                || in_array($review['status'] ?? '', ['pending', 'returned'], true)) {
                setFlash('Closeout could not proceed for '.$code.' WW'.$week.'. Check the schedule, actual work date, and open QA reviews.');
                header('Location: '.$returnUrl, true, 303); exit;
            }

            $newLogs[$key] = [
                'equipment_id' => $equipmentId,
                'equipment_code' => $code,
                'year' => $year,
                'week' => $week,
                'frequency' => $frequency,
                'completed_on' => $workDate,
                'technician' => 'Not recorded in e-PM',
                'user_id' => (int)$currentUser['id'],
                'work_order' => 'Paper PM closeout',
                'remarks' => 'Administrative closeout by '.$currentUser['name'].' ('.$currentUser['employee_no'].'). Administrator confirmed that the work was performed on '.$workDate.' and a paper log sheet was completed. Individual results and signatures were not transcribed.',
                'checklist' => [],
                'closeout_reference_items' => $items,
                'created_at' => date('c'),
            ];
        }

        if ($newLogs) {
            foreach ($newLogs as $log) {
                $data['logs'][] = $log;
                auditAction($data, $currentUser, 'ATTEST_PAPER_PM_CLOSEOUT', $log['equipment_code'].' 2026 WW'.$log['week']
                    .', work date '.$log['completed_on'].'. Administrator confirmed completed paper record.');
            }
            saveData($data);
            setFlash(count($newLogs).' paper PM record(s) finalized.');
        } else {
            setFlash('The selected PM records are already finalized.');
        }
        header('Location: '.$returnUrl, true, 303); exit;
    }
    if ($action === 'save_manual' || $action === 'delete_manual') {
        if (!is_string($_POST['pm_form_token'] ?? null) || !hash_equals($pmFormToken, $_POST['pm_form_token'])) {
            http_response_code(403);
            exit('Reload the user manual form and try again.');
        }
        $id = is_string($_POST['manual_id'] ?? null) ? $_POST['manual_id'] : '';
        $existing = $data['user_manuals'][$id] ?? null;
        $redirect = $_SERVER['PHP_SELF'].'?view=user_manual&year='.$calendarYear;
        if (($id !== '' || $action === 'delete_manual') && (!$existing || $existing['edit_token'] !== ($_POST['edit_token'] ?? null))) {
            setFlash('The manual was removed or revised. Review the current list.');
            header('Location: '.$redirect, true, 303);
            exit;
        }
        if ($action === 'delete_manual') {
            unset($data['user_manuals'][$id]);
            auditAction($data, $currentUser, 'DELETE_USER_MANUAL', $existing['title']);
            saveData($data);
            deleteProcedurePdfFromR2($existing['storage_key'], 'user-manuals');
            setFlash('User manual deleted.');
            header('Location: '.$redirect, true, 303);
            exit;
        }

        $title = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
        $description = is_string($_POST['description'] ?? null) ? trim($_POST['description']) : '';
        $upload = $_FILES['manual_pdf'] ?? [];
        $uploadError = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
        $storageKey = $existing['storage_key'] ?? '';
        $newKey = '';
        $error = '';
        if ($title === '' || strlen($title) > 180 || strlen($description) > 1000) {
            $error = 'Enter a title of up to 180 bytes and a description of up to 1,000 bytes.';
        } elseif ($uploadError === UPLOAD_ERR_NO_FILE && !$existing) {
            $error = 'Choose a PDF to upload.';
        } elseif ($uploadError !== UPLOAD_ERR_NO_FILE) {
            $temp = (string)($upload['tmp_name'] ?? '');
            if ($uploadError !== UPLOAD_ERR_OK || !is_uploaded_file($temp) || ($upload['size'] ?? 0) > PROCEDURE_MAX_BYTES) {
                $error = 'Upload failed. Choose a PDF of 10 MB or less.';
            } elseif (!class_exists('finfo') || strtolower(pathinfo((string)$upload['name'], PATHINFO_EXTENSION)) !== 'pdf'
                || (new finfo(FILEINFO_MIME_TYPE))->file($temp) !== 'application/pdf'
                || file_get_contents($temp, false, null, 0, 5) !== '%PDF-') {
                $error = 'Choose a valid PDF file. PHP Fileinfo must be enabled.';
            } elseif (!procedureR2Configured() || procedureR2Client() === null) {
                $error = 'PDF storage is unavailable. Check the Cloudflare R2 configuration.';
            } else {
                $file = bin2hex(random_bytes(16)).'.pdf';
                if (uploadProcedurePdfToR2($temp, $file, 'user-manuals')) {
                    $newKey = procedureR2Key($file, 'user-manuals');
                } else {
                    $error = 'PDF upload failed. Check the Cloudflare R2 bucket permissions.';
                }
            }
        }
        if ($error !== '') {
            setFlash($error);
            if ($existing) $redirect .= '&edit_manual='.rawurlencode($id).'#manualEditor';
            header('Location: '.$redirect, true, 303);
            exit;
        }
        if ($id === '') $id = bin2hex(random_bytes(16));
        $data['user_manuals'][$id] = [
            'title'=>$title, 'description'=>$description, 'storage_key'=>$newKey ?: $storageKey,
            'edit_token'=>bin2hex(random_bytes(16)), 'updated_at'=>date('c'),
        ];
        auditAction($data, $currentUser, $existing ? 'REVISE_USER_MANUAL' : 'ADD_USER_MANUAL', $title);
        try {
            saveData($data);
        } catch (RuntimeException $exception) {
            if ($newKey !== '') deleteProcedurePdfFromR2($newKey, 'user-manuals');
            throw $exception;
        }
        if ($newKey !== '' && $storageKey !== '') deleteProcedurePdfFromR2($storageKey, 'user-manuals');
        setFlash($existing ? 'User manual updated.' : 'User manual uploaded.');
        header('Location: '.$redirect, true, 303);
        exit;
    }
    if ($action === 'delete_procedure') {
        if (!is_string($_POST['pm_form_token'] ?? null) || !hash_equals($pmFormToken, $_POST['pm_form_token'])) {
            http_response_code(403);
            exit('Reload the procedure form and try again.');
        }
        $id = is_string($_POST['procedure_id'] ?? null) ? $_POST['procedure_id'] : '';
        $procedure = $data['procedures'][$id] ?? null;
        if (!$procedure || ($procedure['edit_token'] ?? '') !== ($_POST['edit_token'] ?? null)) {
            setFlash('The procedure was removed or revised. Review the current procedure list.');
        } else {
            unset($data['procedures'][$id]);
            auditAction($data, $currentUser, 'DELETE_PROCEDURE', $procedure['title'].' · '.$procedure['model']);
            saveData($data);
            setFlash('Procedure deleted.');
        }
        header('Location: '.$_SERVER['PHP_SELF'].'?view=procedure&year='.$calendarYear, true, 303);
        exit;
    }
    if ($action === 'save_procedure') {
        if (!is_string($_POST['pm_form_token'] ?? null) || !hash_equals($pmFormToken, $_POST['pm_form_token'])) {
            http_response_code(403);
            exit('Reload the procedure form and try again.');
        }
        $id = (string)($_POST['procedure_id'] ?? '');
        $existing = $data['procedures'][$id] ?? null;
        $title = trim((string)($_POST['title'] ?? ''));
        $selection = [];
        foreach (['model', 'machine', 'category'] as $field) {
            $selection[$field] = (string)($_POST[$field] ?? '');
        }
        if ($isEngineer) {
            $editableModels = $engineerScope['editable_procedure_models'];
            requireEngineerAccess(isset($editableModels[procedureModelKey($selection['model'])])
                && (!$existing || isset($editableModels[procedureModelKey((string)($existing['model'] ?? ''))])));
        }
        $availableEquipment = procedureEquipmentOptions($data);
        if ($isEngineer) $availableEquipment = array_intersect_key($availableEquipment, $engineerScope['aux']);
        $matchingEquipment = array_filter($availableEquipment,
            fn($option) => $option['model'] === $selection['model']
                && $option['machine'] === $selection['machine']
                && $option['category'] === $selection['category']
        );
        $upload = $_FILES['procedure_pdf'] ?? [];
        $uploadError = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
        $file = $existing['file'] ?? '';
        $error = '';
        $newPath = '';
        $newStorageKey = '';
        $directory = '';
        if ($id !== '' && (!$existing || ($existing['edit_token'] ?? '') !== ($_POST['edit_token'] ?? ''))) {
            $error = 'The procedure has changed. Reopen it before editing.';
        } elseif ($title === '' || strlen($title) > 180) {
            $error = 'Enter a procedure title of up to 180 bytes.';
        } elseif (!$matchingEquipment) {
            $error = 'Select a valid Category, Machine Name, and Model from Equipment / Aux Information.';
        } elseif ($uploadError === UPLOAD_ERR_NO_FILE && !$existing) {
            $error = 'Choose a PDF file to enroll the procedure.';
        } elseif ($uploadError !== UPLOAD_ERR_NO_FILE) {
            $temp = (string)($upload['tmp_name'] ?? '');
            if ($uploadError !== UPLOAD_ERR_OK || !is_uploaded_file($temp) || ($upload['size'] ?? 0) > PROCEDURE_MAX_BYTES) {
                $error = 'PDF upload failed. Choose a PDF within the host upload limit and 10 MB.';
            } elseif (!class_exists('finfo') || strtolower(pathinfo((string)$upload['name'], PATHINFO_EXTENSION)) !== 'pdf'
                || (new finfo(FILEINFO_MIME_TYPE))->file($temp) !== 'application/pdf'
                || file_get_contents($temp, false, null, 0, 5) !== '%PDF-') {
                $error = 'Choose a valid PDF file. PHP Fileinfo must be enabled.';
            } else {
                $file = bin2hex(random_bytes(16)).'.pdf';
                if (procedureR2Configured() && procedureR2Client() !== null) {
                    if (!uploadProcedurePdfToR2($temp, $file)) {
                        $error = 'Cloudflare R2 upload failed. Check the R2 credentials, bucket name, and bucket permissions.';
                    } else {
                        $newStorageKey = procedureR2Key($file);
                    }
                } else {
                    $error = 'Cloudflare R2 is not configured. Add R2_ACCOUNT_ID, R2_ACCESS_KEY_ID, R2_SECRET_ACCESS_KEY, and R2_BUCKET in Render Environment before uploading procedures.';
                }
            }
        }
        if ($error === '') {
            $id = $id !== '' ? $id : bin2hex(random_bytes(16));
            $record = ['title'=>$title] + $selection;
            $record += ['file'=>$file, 'edit_token'=>bin2hex(random_bytes(16)), 'updated_at'=>date('c')];
            if ($newStorageKey !== '') {
                $record['storage_key'] = $newStorageKey;
                unset($record['pdf_location']);
            } elseif (!empty($existing['storage_key'])) {
                $record['storage_key'] = $existing['storage_key'];
            } else {
                $record['pdf_location'] = $existing['pdf_location'] ?? array_intersect_key($existing ?? [], $selection);
            }
            $data['procedures'][$id] = $record;
            auditAction($data,$currentUser,$existing ? 'REVISE_PROCEDURE' : 'ADD_PROCEDURE',
                $record['title'].' · '.$record['model'].' · '.$record['machine'].' · '.$record['category']);
            try {
                saveData($data);
            } catch (RuntimeException $exception) {
                if ($newStorageKey !== '') deleteProcedurePdfFromR2($newStorageKey);
                if ($newPath !== '') @unlink($newPath);
                throw $exception;
            }
            if ($existing && $newStorageKey !== '') {
                if (!empty($existing['storage_key'])) {
                    deleteProcedurePdfFromR2((string)$existing['storage_key']);
                } else {
                    $oldPath = findProcedureAttachment($existing);
                    if ($oldPath !== '') @unlink($oldPath);
                }
            }
            setFlash($existing ? 'Procedure updated.' : 'Procedure enrolled.');
        } else {
            setFlash($error);
        }
        header('Location: '.$_SERVER['PHP_SELF'].'?view=procedure&year='.$calendarYear.($id !== '' ? '&procedure='.rawurlencode($id) : '')); exit;
    }
    if ($action === 'update_profile') {
        $email=strtolower(trim((string)($_POST['email']??''))); $wantsNotifications=$email!=='' && isset($_POST['email_notifications']); $photoPath=''; $photoError='';
        if ($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL)) setFlash('Enter a valid email address or leave it blank.');
        else {
            if (isset($_FILES['profile_photo']) && ($_FILES['profile_photo']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE) [$photoPath,$photoError]=saveEnrollmentPhoto('profile_photo');
            if ($photoError!=='') setFlash($photoError);
            else { foreach ($data['users'] as &$user) if ((int)$user['id']===(int)$currentUser['id']) { $user['email']=$email; $user['email_notifications']=$wantsNotifications; if ($photoPath!=='') $user['photo']=$photoPath; } unset($user); auditAction($data,$currentUser,'UPDATE_PROFILE','Email, notification preference, or profile photo updated.'); saveData($data); setFlash('Profile updated successfully.'); }
        }
        header('Location: '.$_SERVER['PHP_SELF'].'?view=profile'); exit;
    }
    if ($action === 'change_own_password') {
        $currentPassword=(string)($_POST['current_password']??''); $newPassword=(string)($_POST['new_password']??''); $confirm=(string)($_POST['confirm_password']??'');
        if (!password_verify($currentPassword,(string)$currentUser['password_hash'])) setFlash('Current password is incorrect.');
        elseif (strlen($newPassword)<8) setFlash('New password must contain at least 8 characters.');
        elseif ($newPassword!==$confirm) setFlash('New password confirmation does not match.');
        else { foreach ($data['users'] as &$user) if ((int)$user['id']===(int)$currentUser['id']) $user['password_hash']=password_hash($newPassword,PASSWORD_DEFAULT); unset($user); auditAction($data,$currentUser,'CHANGE_PASSWORD','User changed own password.'); saveData($data); setFlash('Password changed successfully.'); }
        header('Location: '.$_SERVER['PHP_SELF'].'?view=profile'); exit;
    }
    if ($action === 'reset_user_password') {
        $targetId=(int)($_POST['user_id']??0); $newPassword=(string)($_POST['new_password']??'');
        if (strlen($newPassword)<8) setFlash('Reset password must contain at least 8 characters.');
        else { foreach ($data['users'] as &$user) if ((int)$user['id']===$targetId && ($user['status']??'')==='approved') { $user['password_hash']=password_hash($newPassword,PASSWORD_DEFAULT); auditAction($data,$currentUser,'RESET_USER_PASSWORD','Password reset for '.$user['employee_no'].' - '.$user['name'].'.'); } unset($user); saveData($data); setFlash('User password reset successfully.'); }
        header('Location: '.$_SERVER['PHP_SELF'].'?view=admin'); exit;
    }
    if ($action === 'send_test_email') {
        $adminEmail=trim((string)($currentUser['email']??''));
        $testResult=sendBrevoTestEmail($adminEmail,(string)($currentUser['name']??'Administrator'));
        auditAction($data,$currentUser,'SEND_TEST_EMAIL',$testResult['ok']?'Brevo API test accepted for '.$adminEmail:$testResult['message']);
        saveData($data);
        setFlash($testResult['message']);
        header('Location: '.$_SERVER['PHP_SELF'].'?view=admin'); exit;
    }
    if ($action === 'send_due_email') {
        $result=sendDueEmailNotifications($data,true); auditAction($data,$currentUser,'SEND_DUE_EMAIL','Due items: '.$result['due'].', sent: '.$result['sent'].', failed: '.$result['failed'].'.'); saveData($data);
        setFlash('Email notification result: '.$result['sent'].' sent, '.$result['failed'].' failed for '.$result['due'].' open PM item(s).'); header('Location: '.$_SERVER['PHP_SELF'].'?view=admin'); exit;
    }
    if ($action === 'edit_user_account' || $action === 'delete_user_account') {
        $targetId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $target = $targetId === false ? null : findUser($data, $targetId);
        $name = is_string($_POST['full_name'] ?? null) ? trim($_POST['full_name']) : '';
        $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
        $stations = submittedUserStations();
        if (!$target) {
            setFlash('User account was not found.');
        } elseif ($targetId === (int)$currentUser['id'] || ($target['role'] ?? '') === 'admin') {
            setFlash('Administrator accounts are protected.');
        } elseif ($action === 'edit_user_account' && ($name === '' || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) || $stations === null)) {
            setFlash('Enter a name, a valid email address or a blank email, and valid stations.');
        } else {
            foreach ($data['users'] as $index => $user) {
                if ((int)$user['id'] !== $targetId) continue;
                $details = $user['employee_no'].' - '.$user['name'];
                if ($action === 'delete_user_account') {
                    unset($data['users'][$index]);
                    $data['users'] = array_values($data['users']);
                    auditAction($data, $currentUser, 'DELETE_USER_ACCOUNT', $details);
                    saveData($data);
                    setFlash('User account deleted.');
                } else {
                    $data['users'][$index] = array_replace($user, [
                        'name' => $name,
                        'full_name' => $name,
                        'email' => $email,
                        'email_notifications' => $email !== '' && isset($_POST['email_notifications']),
                        'stations' => $stations,
                    ]);
                    auditAction($data, $currentUser, 'EDIT_USER_ACCOUNT', $details);
                    saveData($data);
                    setFlash('User account updated.');
                }
                break;
            }
        }
        header('Location: '.$_SERVER['PHP_SELF'].'?view=admin#userAccounts', true, 303); exit;
    }
    if ($action === 'approve_user' || $action === 'reject_user') {
        $targetId=(int)($_POST['user_id']??0); $newStatus=$action==='approve_user'?'approved':'rejected';
        foreach ($data['users'] as &$user) {
            if ((int)$user['id'] !== $targetId || ($user['role'] ?? '') === 'admin') continue;
            $roleByDesignation = ['Administrator' => 'admin', 'QA' => 'qa'];
            $user['status'] = $newStatus;
            $user['role'] = $newStatus === 'approved' ? ($roleByDesignation[$user['designation'] ?? ''] ?? 'user') : 'user';
            $user['approved_at'] = $newStatus === 'approved' ? date('c') : null;
            $user['approved_by'] = $currentUser['employee_no'];
            auditAction($data, $currentUser, strtoupper($newStatus).'_USER', $user['employee_no'].' - '.$user['name'].' as '.$user['designation']);
            break;
        }
        unset($user); saveData($data); setFlash('User request '.$newStatus.'.'); header('Location: '.$_SERVER['PHP_SELF'].'?view=admin'); exit;
    }
    if ($action === 'change_admin_password') {
        $currentPassword=(string)($_POST['current_password']??''); $newPassword=(string)($_POST['new_password']??''); $confirm=(string)($_POST['confirm_password']??'');
        if (!password_verify($currentPassword,(string)$currentUser['password_hash'])) setFlash('Current Administrator password is incorrect.');
        elseif (strlen($newPassword)<8) setFlash('New password must contain at least 8 characters.');
        elseif ($newPassword!==$confirm) setFlash('New password confirmation does not match.');
        else { foreach ($data['users'] as &$user) if ((int)$user['id']===(int)$currentUser['id']) $user['password_hash']=password_hash($newPassword,PASSWORD_DEFAULT); unset($user); auditAction($data,$currentUser,'CHANGE_PASSWORD','Administrator password changed.'); saveData($data); setFlash('Administrator password changed successfully.'); }
        header('Location: '.$_SERVER['PHP_SELF'].'?view=admin'); exit;
    }
    if ($action === 'set_frequency') {
        $id=(int)($_POST['id']??0); $week=(int)($_POST['week']??0); $freq=(string)($_POST['frequency']??'');
        $updatedDueDate='';
        if ($week>=1 && $week<=$weekCount && in_array($freq,['','W','M','Q','H','A'],true)) {
            foreach ($data['equipment'] as &$eq) if ((int)$eq['id']===$id) {
                if ($calendarYear === APP_YEAR) $plan =& $eq;
                else $plan =& $eq['calendar_by_year'][$calendarYear];
                $plan['schedule'] ??= array_fill(0,$weekCount,'');
                $plan['schedule'][$week-1]=$freq;
                if (!isset($plan['due_dates']) || !is_array($plan['due_dates'])) $plan['due_dates']=array_fill(0,$weekCount,'');
                if ($freq==='') $plan['due_dates'][$week-1]='';
                else {
                    $savedDate=(string)($plan['due_dates'][$week-1]??'');
                    $referenceDate=$savedDate!=='' ? new DateTimeImmutable($savedDate) : (new DateTimeImmutable())->setISODate($calendarYear,$week)->modify('+5 days');
                    $plan['due_dates'][$week-1]=advanceToPreviousScheduleDay($referenceDate)->format('Y-m-d');
                }
                $updatedDueDate=(string)($plan['due_dates'][$week-1]??'');
                unset($plan);
            }
            unset($eq); auditAction($data,$currentUser,'UPDATE_SCHEDULE','Equipment record '.$id.', '.$calendarYear.' WW'.$week.' changed to '.($freq?:'blank').'.'); saveData($data);
        }
        header('Content-Type: application/json'); echo json_encode(['ok'=>true,'due_date'=>$updatedDueDate]); exit;
    }
    if ($action === 'save_equipment') {
        $id=(int)($_POST['id']??0); $name=trim((string)($_POST['name']??'')); $code=trim((string)($_POST['code']??'')); $enrollmentDate=(string)($_POST['enrollment_date']??''); $startWeek=(int)($_POST['start_week']??0);
        $postedFrequencies=is_array($_POST['frequencies']??null)?array_map('strval',$_POST['frequencies']):[]; $frequencies=array_values(array_intersect(['W','M','Q','H','A'],$postedFrequencies)); $primaryFrequency=$frequencies[0]??'';
        $parsedEnrollmentDate=DateTimeImmutable::createFromFormat('!Y-m-d',$enrollmentDate); $dateErrors=DateTimeImmutable::getLastErrors();
        $validDate=$parsedEnrollmentDate!==false && ($dateErrors===false || (($dateErrors['warning_count']??0)===0 && ($dateErrors['error_count']??0)===0));
        if ($validDate && $startWeek>=1 && $startWeek<=$weekCount) {
            $weekday=(int)$parsedEnrollmentDate->format('N');
            $enrollmentDate=(new DateTimeImmutable())->setISODate($calendarYear,$startWeek,$weekday)->format('Y-m-d');
        }
        if ($name==='' || $code==='' || !$frequencies || !$validDate || $startWeek<1 || $startWeek>$weekCount) { setFlash('Equipment name, Equipment ID, at least one applicable frequency, a valid start date, and a starting work week are required.'); }
        else {
            $generated = scheduleFromEnrollmentDate($enrollmentDate, $frequencies, $calendarYear);
            $plan = $generated + [
                'planned_due_date'=>$enrollmentDate, 'planned_frequency'=>$primaryFrequency,
                'planned_frequencies'=>$frequencies, 'enrolled_on'=>$enrollmentDate,
                'start_week'=>$startWeek, 'schedule_mode'=>'enrollment_combined', 'schedule_rule_version'=>2,
            ];
            if ($id === 0) {
                $id = $data['next_id']++;
                $data['equipment'][] = ['id'=>$id,'name'=>$name,'code'=>$code,'schedule'=>[],'due_dates'=>[]];
            }
            foreach ($data['equipment'] as &$eq) {
                if ((int)$eq['id'] !== $id) continue;
                $eq['name'] = $name;
                $eq['code'] = $code;
                if ($calendarYear === APP_YEAR) $eq = array_replace($eq, $plan);
                else $eq['calendar_by_year'][$calendarYear] = $plan;
                auditAction($data,$currentUser,'SAVE_EQUIPMENT',$code.' - '.$name.', '.$calendarYear.' schedule starting '.$enrollmentDate.'.');
                saveData($data);
                setFlash('Equipment and '.$calendarYear.' PM schedule saved.');
                break;
            }
            unset($eq);
        }
        header('Location: '.$_SERVER['PHP_SELF'].$manageScheduleUrl); exit;
    }
    if ($action === 'delete_equipment') {
        $id=(int)($_POST['id']??0);
        foreach ($data['qa_reviews'] ?? [] as $key => $review) {
            if ((int)$review['log']['equipment_id'] === $id) unset($data['qa_reviews'][$key]);
        }
        $data['equipment']=array_values(array_filter($data['equipment'],fn($eq)=>(int)$eq['id']!==$id));
        $data['logs']=array_values(array_filter($data['logs'],fn($log)=>(int)$log['equipment_id']!==$id));
        auditAction($data,$currentUser,'DELETE_EQUIPMENT','Equipment record '.$id.' removed.'); saveData($data); setFlash('Equipment removed.');
    }
    if ($action === 'save_aux_information') {
        $id=(int)($_POST['id']??0); $postedValues=is_array($_POST['values']??null)?$_POST['values']:[]; $values=[];
        for ($i=0;$i<count($data['aux_headers']);$i++) $values[]=trim((string)($postedValues[$i]??''));
        $machineIdAvailable = true;
        if ($isEngineer && $id === 0) {
            requireEngineerAccess(in_array($values[5], $engineerStations, true));
            $machineId = normalizedMachineId($values[0]);
            // An Aux entry must not bring an existing machine into the Engineer's scope.
            foreach ($data['aux_information'] as $row) {
                if (normalizedMachineId(normalizeAuxInformationRow($row['values'] ?? [])[0]) === $machineId) {
                    $machineIdAvailable = false;
                    break;
                }
            }
            foreach ($data['equipment'] as $machine) {
                if (normalizedMachineId($machine['code']) === $machineId) {
                    $machineIdAvailable = false;
                    break;
                }
            }
        }
        if ($isEngineer && $id === 0 && ($values[0] === '' || $values[1] === '')) {
            setFlash('Enter a Machine ID and Machine Name.');
        } elseif (!$machineIdAvailable) {
            setFlash('That Machine ID is already in use. Ask an Administrator to update the existing record.');
        } elseif (!array_filter($values,fn($value)=>$value!=='')) setFlash('Enter at least one equipment or auxiliary information value.');
        elseif ($id===0) {
            $id=$data['next_aux_id']++; $data['aux_information'][]=['id'=>$id,'values'=>$values];
            auditAction($data,$currentUser,'ADD_AUX_INFORMATION','Equipment / Aux Information record '.$id.' added.'); saveData($data); setFlash('Equipment / Aux Information record added.');
        } else {
            $updated=false;
            foreach ($data['aux_information'] as &$row) if ((int)($row['id']??0)===$id) { $row['values']=$values; $updated=true; break; }
            unset($row);
            if ($updated) { auditAction($data,$currentUser,'EDIT_AUX_INFORMATION','Equipment / Aux Information record '.$id.' updated.'); saveData($data); setFlash('Equipment / Aux Information record updated.'); }
            else setFlash('Equipment / Aux Information record was not found.');
        }
        header('Location: '.$_SERVER['PHP_SELF'].'?view=aux'); exit;
    }
    if ($action === 'delete_aux_information') {
        $id=(int)($_POST['id']??0); $before=count($data['aux_information']);
        $data['aux_information']=array_values(array_filter($data['aux_information'],fn($row)=>(int)($row['id']??0)!==$id));
        if (count($data['aux_information'])<$before) { auditAction($data,$currentUser,'DELETE_AUX_INFORMATION','Equipment / Aux Information record '.$id.' deleted.'); saveData($data); setFlash('Equipment / Aux Information record deleted.'); }
        else setFlash('Equipment / Aux Information record was not found.');
        header('Location: '.$_SERVER['PHP_SELF'].'?view=aux'); exit;
    }
    if ($action === 'create_checklist_template') {
        $modelNumber=trim((string)($_POST['model_number']??'')); $modelExists=false;
        $category=(string)($_POST['checklist_category']??'');
        $machine=(string)($_POST['checklist_machine']??'');
        foreach ($data['aux_information'] as $auxRow) {
            $values=normalizeAuxInformationRow($auxRow['values']??[]);
            if ($values[7]==='' || strcasecmp($values[7],$modelNumber)!==0) continue;
            if ($isEngineer && !isset($engineerScope['aux'][(int)$auxRow['id']])) continue;
            if (($category!=='' && $values[4]!==$category) || ($machine!=='' && $values[1]!==$machine)) continue;
            $modelNumber=$values[7];
            $modelExists=true;
            break;
        }
        if (!$modelExists) setFlash('Select a matching Model Number from Equipment / Aux Information.');
        elseif (findChecklistTemplateByModel($data,$modelNumber)) setFlash('A checklist template already exists for model '.$modelNumber.'.');
        else { $data['checklist_templates'][]=['id'=>$data['next_checklist_template_id']++,'model_number'=>$modelNumber,'items'=>[]]; auditAction($data,$currentUser,'CREATE_CHECKLIST_TEMPLATE',$modelNumber.' model checklist created.'); saveData($data); setFlash('Blank checklist created for model '.$modelNumber.'.'); }
        $query=http_build_query(['view'=>'checklists','model_number'=>$modelNumber,'checklist_category'=>$category,'checklist_machine'=>$machine]);
        header('Location: '.$_SERVER['PHP_SELF'].'?'.$query); exit;
    }
    if ($action === 'delete_checklist_template') {
        $templateId=(int)($_POST['template_id']??0); $data['checklist_templates']=array_values(array_filter($data['checklist_templates'],fn($template)=>(int)$template['id']!==$templateId)); auditAction($data,$currentUser,'DELETE_CHECKLIST_TEMPLATE','Checklist template '.$templateId.' deleted.'); saveData($data); setFlash('Checklist template deleted.'); header('Location: '.$_SERVER['PHP_SELF'].'?view=checklists'); exit;
    }
    if ($action === 'save_checklist_item') {
        $templateId=(int)($_POST['template_id']??0); $itemId=(int)($_POST['item_id']??0); $checkItem=trim((string)($_POST['check_item']??'')); $posted=is_array($_POST['frequencies']??null)?array_map('strval',$_POST['frequencies']):[]; $frequencies=array_values(array_intersect(['S','W','M','Q','H','A'],$posted)); $modelNumber='';
        if ($checkItem==='' || !$frequencies) setFlash('Check Item and at least one frequency are required.');
        else foreach ($data['checklist_templates'] as &$template) if ((int)$template['id']===$templateId) { $modelNumber=$template['model_number']; if ($itemId===0) $template['items'][]=['id'=>$data['next_checklist_item_id']++,'check_item'=>$checkItem,'frequencies'=>$frequencies]; else foreach ($template['items'] as &$item) if ((int)$item['id']===$itemId) { $item=['id'=>$itemId,'check_item'=>$checkItem,'frequencies'=>$frequencies]; break; } unset($item); auditAction($data,$currentUser,$itemId===0?'ADD_CHECKLIST_ITEM':'EDIT_CHECKLIST_ITEM',$modelNumber.' - '.$checkItem); saveData($data); setFlash('Checklist item saved.'); break; } unset($template);
        header('Location: '.$_SERVER['PHP_SELF'].'?view=checklists&model_number='.urlencode($modelNumber)); exit;
    }
    if ($action === 'delete_checklist_item') {
        $templateId=(int)($_POST['template_id']??0); $itemId=(int)($_POST['item_id']??0); $modelNumber=''; foreach ($data['checklist_templates'] as &$template) if ((int)$template['id']===$templateId) { $modelNumber=$template['model_number']; $template['items']=array_values(array_filter($template['items']??[],fn($item)=>(int)$item['id']!==$itemId)); break; } unset($template); auditAction($data,$currentUser,'DELETE_CHECKLIST_ITEM',$modelNumber.' checklist item '.$itemId.' deleted.'); saveData($data); setFlash('Checklist item deleted.'); header('Location: '.$_SERVER['PHP_SELF'].'?view=checklists&model_number='.urlencode($modelNumber)); exit;
    }
    if (in_array($action, ['save_qa_rules', 'complete_pm', 'complete_callback', 'review_pm', 'callback_pm'], true)
        && (!is_string($_POST['pm_form_token'] ?? null) || !hash_equals($pmFormToken, $_POST['pm_form_token']))) {
        http_response_code(403);
        exit('The PM form has expired. Reload the page and try again.');
    }
    if ($action === 'save_qa_rules') {
        foreach ($qaRuleLabels as $rule => $label) {
            $qaRules[$rule] = ($_POST['qa_rules'][$rule] ?? null) === '1';
        }
        $data['qa_approval_settings'] = $qaRules;
        $enabled = array_intersect_key($qaRuleLabels, array_filter($qaRules));
        auditAction($data, $currentUser, 'SAVE_QA_RULES', $enabled ? 'QA required for '.implode(', ', $enabled).'.' : 'All QA approval options cleared.');
        saveData($data);
        setFlash('QA approval settings saved.');
        header('Location: '.$_SERVER['PHP_SELF'].'?view=configuration#qa-settings'); exit;
    }
    if ($action === 'complete_callback') {
        // Backward-compatible POST handling for older pages. New dashboard actions
        // open the standard PM Completion Log Sheet and submit through complete_pm.
        $key = (string)($_POST['callback_key'] ?? '');
        $review = $data['qa_reviews'][$key] ?? null;
        if (!$canSubmitPm) {
            http_response_code(403);
            exit('Maintenance access is required to complete callback work.');
        }
        if (!$review || ($review['type'] ?? '') !== 'callback'
            || !(($review['status'] ?? '') === 'returned'
                || (($review['status'] ?? '') === 'pending' && empty($review['maintenance_completed'])))) {
            setFlash('This callback is no longer available. Refresh the dashboard and check its latest status.');
        } else {
            setFlash('Open Mark Complete again and complete the PM Completion Log Sheet to resubmit this callback to QA.');
        }
        header('Location: '.$_SERVER['PHP_SELF'].'?view=dashboard&year='.$calendarYear); exit;
    }
    if ($action === 'review_pm') {
        $key = (string)($_POST['pm_key'] ?? '');
        $review = $data['qa_reviews'][$key] ?? null;
        $decision = (string)($_POST['decision'] ?? '');
        $comment = trim((string)($_POST['qa_comment'] ?? ''));
        if (!$isQa) {
            http_response_code(403);
            exit('QA access is required to review a PM.');
        }
        if (!$review || $review['status'] !== 'pending'
            || $review['submission_id'] !== ($_POST['submission_id'] ?? '')) {
            setFlash('This PM submission has already changed. Open the latest submission to review it.');
        } elseif ((int)$review['log']['user_id'] === (int)$currentUser['id']) {
            setFlash('A different QA user must review this PM.');
        } elseif (!in_array($decision, ['approve', 'return'], true) || ($decision === 'return' && $comment === '')) {
            setFlash('Choose a QA decision and enter a reason when returning a PM.');
        } else {
            $log = $review['log'];
            $signoff = [
                'user_id' => $currentUser['id'],
                'reviewer' => $currentUser['name'].' ('.$currentUser['employee_no'].')',
                'reviewed_at' => date('c'),
                'comment' => $comment
            ];
            $reference = $log['equipment_code'].', '.$log['year'].' WW'.$log['week'].', '.$log['frequency'];
            $isCallback = ($review['type'] ?? '') === 'callback';
            if ($decision === 'approve' && $isCallback) {
                foreach ($data['logs'] as &$targetLog) {
                    if (callbackReviewKey($targetLog) !== $key) continue;
                    $callbackNumber = applyCallback($targetLog, $log, $signoff);
                    unset($data['qa_reviews'][$key]);
                    auditAction($data, $currentUser, 'QA_APPROVE_CALLBACK', $reference.', callback '.$callbackNumber.' approved. '.$comment);
                    saveData($data);
                    setFlash('QA approval recorded. The callback update has been applied.');
                    break;
                }
                unset($targetLog);
                if (!isset($callbackNumber)) setFlash('The original PM record could not be found.');
                header('Location: '.$_SERVER['PHP_SELF'].'?view=dashboard&year='.$calendarYear); exit;
            }
            if ($decision === 'approve') {
                $log['qa_approval'] = $signoff;
                $log['qa_due_date'] = $review['due_date'];
                $data['logs'][] = $log;
                unset($data['qa_reviews'][$key]);
                auditAction($data, $currentUser, 'QA_APPROVE_PM', $reference.' approved and marked complete. '.$comment);
                setFlash('QA approval recorded. PM marked complete for '.$log['equipment_code'].'.');
            } else {
                $data['qa_reviews'][$key]['status'] = 'returned';
                unset($data['qa_reviews'][$key]['maintenance_completed']);
                $data['qa_reviews'][$key]['review'] = $signoff;
                auditAction($data, $currentUser, $isCallback ? 'QA_RETURN_CALLBACK' : 'QA_RETURN_PM', $reference.' returned: '.$comment);
                setFlash($isCallback ? 'Callback returned to maintenance for correction.' : 'PM returned to maintenance for correction.');
            }
            saveData($data);
        }
    }
    if ($action === 'complete_pm') {
        $id=(int)($_POST['id']??0); $week=(int)($_POST['week']??0); $frequency=(string)($_POST['frequency']??''); $equipmentRecord=null;
        foreach ($data['equipment'] as $eq) if ((int)$eq['id']===$id) { $equipmentRecord=calendarEquipment($eq, $calendarYear); break; }
        $checklist=[]; $validationError='';
        // Priority-table completions carry the exact QA review key for both
        // callback submissions and ordinary PMs returned for correction.
        $callbackKey = trim((string)($_POST['callback_key'] ?? ''));
        $priorityReview = $callbackKey !== '' ? ($data['qa_reviews'][$callbackKey] ?? null) : null;
        $isCallbackCompletion = $callbackKey !== '' && (($priorityReview['type'] ?? '') === 'callback');
        $isReturnedPmCompletion = $callbackKey !== '' && is_array($priorityReview)
            && (($priorityReview['type'] ?? '') !== 'callback')
            && (($priorityReview['status'] ?? '') === 'returned');
        $isPriorityCompletion = $isCallbackCompletion || $isReturnedPmCompletion;
        $review = $isPriorityCompletion ? $priorityReview : null;
        $year = $isPriorityCompletion ? (int)($review['log']['year'] ?? $calendarYear) : $calendarYear;
        $key = $year.'-'.$id.'-'.$week;
        if (!$isPriorityCompletion) $review = $data['qa_reviews'][$key] ?? null;
        [$expectedFrequency, $dueDate] = $equipmentRecord && $week >= 1 && $week <= $weekCount
            ? pmScheduleOccurrence($equipmentRecord, $year, $week) : ['', ''];
        $performedOn = (string)($_POST['completed_on'] ?? date('Y-m-d'));
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $performedOn);
        if (!$equipmentRecord || !in_array($frequency, ['W', 'M', 'Q', 'H', 'A'], true) || $week < 1 || $week > $weekCount) {
            $validationError = 'The PM request does not match a valid equipment schedule.';
        } elseif ($isPriorityCompletion && (
            (int)($review['log']['equipment_id'] ?? 0) !== $id
            || (int)($review['log']['week'] ?? 0) !== $week
            || (string)($review['log']['frequency'] ?? '') !== $frequency
            || (($review['status'] ?? '') !== 'returned'
                && !($isCallbackCompletion && ($review['status'] ?? '') === 'pending' && empty($review['maintenance_completed'])))
        )) {
            $validationError = 'This returned task is no longer available for completion. Refresh the dashboard.';
        } elseif (!$isCallbackCompletion && ($dueDate === '' || $frequency !== $expectedFrequency)) {
            $validationError = 'The PM request does not match a scheduled occurrence with a due date.';
        } elseif (!$parsedDate || $parsedDate->format('Y-m-d') !== $performedOn || $performedOn > date('Y-m-d')) {
            $validationError = 'Enter a valid PM work date on or before today.';
        } elseif (!$isCallbackCompletion && ($review['status'] ?? '') === 'pending') {
            $validationError = 'This PM is already pending QA approval.';
        } elseif (!$isCallbackCompletion) {
            foreach ($data['logs'] as $existingLog) {
                if ((int)$existingLog['year'] === $year && (int)$existingLog['equipment_id'] === $id
                    && (int)$existingLog['week'] === $week) {
                    $validationError = 'This PM has already been completed.';
                    break;
                }
            }
        }
        $template=$equipmentRecord?findChecklistTemplate($data,(string)$equipmentRecord['code']):null;
        if ($validationError==='' && $template) {
            $requiredItems=array_values(array_filter($template['items']??[],fn($row)=>checklistItemAppliesToFrequency($row['frequencies']??[],$frequency))); $results=$_POST['check_result']??[]; $findings=$_POST['check_remarks']??[];
            foreach ($requiredItems as $number=>$row) {
                $itemId=(int)$row['id']; $result=(string)($results[$itemId]??''); $remark=trim((string)($findings[$itemId]??''));
                if (!in_array($result,['OK','NG','N/A'],true)) { $validationError='Complete every required checklist result.'; break; }
                if ($result==='NG' && $remark==='') { $validationError='Enter remarks for every NG result.'; break; }
                $checklist[]=['no'=>$number+1,'item'=>$row['check_item'],'result'=>$result,'remarks'=>$remark];
            }
        }
        if ($validationError!=='') setFlash($validationError);
        else {
            $log=['equipment_id'=>$id,'equipment_code'=>$equipmentRecord['code'],'frequency'=>$frequency,'week'=>$week,'year'=>$year,'completed_on'=>$performedOn,'technician'=>$currentUser['name'].' ('.$currentUser['employee_no'].')','user_id'=>$currentUser['id'],'work_order'=>'FF ASM 10','remarks'=>trim((string)($_POST['remarks']??'')),'checklist'=>$checklist,'created_at'=>date('c')];
            $reference = $equipmentRecord['code'].', '.$year.' WW'.$week.', '.$frequency;
            if ($isCallbackCompletion) {
                $log['callback_remarks'] = (string)($review['log']['remarks'] ?? '');
                $data['qa_reviews'][$callbackKey]['log'] = $log;
                $data['qa_reviews'][$callbackKey]['status'] = 'pending';
                $data['qa_reviews'][$callbackKey]['maintenance_completed'] = true;
                $data['qa_reviews'][$callbackKey]['submission_id'] = bin2hex(random_bytes(16));
                unset($data['qa_reviews'][$callbackKey]['review']);
                auditAction($data, $currentUser, 'COMPLETE_CALLBACK', $reference.' callback completion log sheet submitted for QA re-approval.');
                setFlash('Callback completion log sheet submitted. Pending QA re-approval.');
            } elseif ($isReturnedPmCompletion) {
                // Resubmit the corrected PM against its existing QA review so it
                // re-enters the same QA approval queue without creating a duplicate.
                $data['qa_reviews'][$callbackKey]['log'] = $log;
                $data['qa_reviews'][$callbackKey]['status'] = 'pending';
                $data['qa_reviews'][$callbackKey]['maintenance_completed'] = true;
                $data['qa_reviews'][$callbackKey]['submission_id'] = bin2hex(random_bytes(16));
                unset($data['qa_reviews'][$callbackKey]['review']);
                auditAction($data, $currentUser, 'RESUBMIT_RETURNED_PM', $reference.' correction completion log sheet submitted for QA re-approval.');
                setFlash('Correction completion log sheet submitted. Pending QA re-approval.');
            } elseif ($review || $qaRules[$dueDate < date('Y-m-d') ? 'overdue' : 'on_schedule']) {
                $data['qa_reviews'][$key] = [
                    'submission_id' => bin2hex(random_bytes(16)),
                    'status' => 'pending',
                    'due_date' => $dueDate,
                    'log' => $log,
                ];
                auditAction($data, $currentUser, 'SUBMIT_PM_FOR_QA', $reference.' submitted for QA approval.');
                setFlash('PM log sheet submitted. Pending QA approval.');
            } else {
                $data['logs'][] = $log;
                auditAction($data, $currentUser, 'COMPLETE_PM', $reference.' PM marked complete with '.count($checklist).' checklist item(s).');
                setFlash('PM completion recorded under '.$currentUser['name'].'.');
            }
            saveData($data);
        }
    }
    if ($action === 'callback_pm') {
        $recordIndex=(int)($_POST['record_index']??-1); $equipmentId=(int)($_POST['equipment_id']??0); $recordWeek=max(1,min($weekCount,(int)($_POST['record_ww']??0))); $callbackAction=trim((string)($_POST['callback_action']??''));
        $results=is_array($_POST['callback_result']??null)?$_POST['callback_result']:[]; $remarks=is_array($_POST['callback_remarks']??null)?$_POST['callback_remarks']:[]; $validationError='';
        $log=$data['logs'][$recordIndex]??null;
        $key = is_array($log) ? callbackReviewKey($log) : '';
        $review = $data['qa_reviews'][$key] ?? null;
        if ($key === '' || $key !== ($_POST['callback_key'] ?? '') || (int)$log['equipment_id'] !== $equipmentId
            || (int)($log['year'] ?? APP_YEAR) !== $calendarYear || (int)$log['week'] !== $recordWeek || (string)count($log['callback_history'] ?? []) !== ($_POST['callback_version'] ?? '')) {
            $validationError='The PM record changed. Reload it before submitting a callback.';
        } elseif (($review['status'] ?? '') === 'pending') $validationError='This callback is already pending QA approval.';
        elseif ($callbackAction==='') $validationError='Enter the action performed during the callback.';
        elseif (empty($log['checklist']) || !is_array($log['checklist'])) $validationError='This PM record has no checklist available for callback.';
        else {
            $updatedChecklist=[];
            foreach ($log['checklist'] as $index=>$storedItem) {
                $result=(string)($results[$index]??''); $itemRemark=trim((string)($remarks[$index]??''));
                if (!in_array($result,['OK','NG','N/A'],true)) { $validationError='Complete every callback checklist result.'; break; }
                if ($result==='NG' && $itemRemark==='') { $validationError='Enter remarks for every NG callback result.'; break; }
                $updatedChecklist[]=['no'=>(int)($storedItem['no']??($index+1)),'item'=>(string)($storedItem['item']??''),'result'=>$result,'remarks'=>$itemRemark];
            }
        }
        if ($validationError!=='') setFlash($validationError);
        else {
            $submission = [
                'equipment_code'=>(string)($log['equipment_code'] ?? $equipmentId),
                'equipment_id'=>$equipmentId,
                'year'=>(int)($log['year'] ?? $data['year']),
                'week'=>$recordWeek,
                'frequency'=>(string)($log['frequency'] ?? ''),
                'technician'=>$currentUser['name'].' ('.$currentUser['employee_no'].')',
                'user_id'=>$currentUser['id'],
                'remarks'=>$callbackAction,
                'checklist'=>$updatedChecklist,
                'created_at'=>date('c'),
            ];
            $reference = $submission['equipment_code'].', '.$submission['year'].' WW'.$recordWeek;
            if ($review || $qaRules['callback']) {
                $data['qa_reviews'][$key] = [
                    'type'=>'callback',
                    'submission_id'=>bin2hex(random_bytes(16)),
                    // A callback is work to be corrected by maintenance first.
                    // After Mark Complete it transitions to pending QA approval.
                    'status'=>'returned',
                    'log'=>$submission,
                ];
                auditAction($data, $currentUser, 'SUBMIT_CALLBACK_FOR_MAINTENANCE', $reference.' callback assigned for maintenance completion.');
                setFlash('Callback assigned for maintenance. It is now available in Priority Callback Tasks.');
            } else {
                $callbackNumber = applyCallback($data['logs'][$recordIndex], $submission);
                auditAction($data, $currentUser, 'PM_CALLBACK', $reference.', callback '.$callbackNumber.': '.$callbackAction);
                setFlash('Callback correction saved.');
            }
            saveData($data);
        }
        header('Location: '.$_SERVER['PHP_SELF'].'?view=records&equipment_id='.$equipmentId.'&record_ww='.$recordWeek.'&year='.$calendarYear); exit;
    }
    if ($action === 'reset_data') { $users=$data['users']; $nextUserId=$data['next_user_id']; $auditLogs=$data['audit_logs']; $procedures=$data['procedures']??[]; $manuals=$data['user_manuals']??[]; $data=initialData(); $data['user_manuals']=$manuals; $data['qa_approval_settings']=$qaRules; $data['procedures']=$procedures; $data['users']=$users; $data['next_user_id']=$nextUserId; $data['audit_logs']=$auditLogs; auditAction($data,$currentUser,'RESET_SCHEDULE','Reference schedule restored.'); saveData($data); setFlash('Reference schedule restored.'); }
    $returnWeek=isset($_POST['return_ww']) ? max(1,min($weekCount,(int)$_POST['return_ww'])) : 0;
    header('Location: '.$_SERVER['PHP_SELF'].($returnWeek?'?view=dashboard&ww='.$returnWeek.'&year='.$calendarYear:((($_GET['view']??'')==='manage')?$manageScheduleUrl:''))); exit;
}

// Reminder emails are sent by the daily 08:00 cron task (PM_RUN_REMINDERS) or the admin button
// Send Due Email Now, not on page views, so failures cannot repeat on every request.
if (isset($dataLock) && is_resource($dataLock)) { flock($dataLock, LOCK_UN); fclose($dataLock); }

if ($isEngineer) {
    // Scope the presentation only, preserving record keys used by callback forms.
    $data['equipment'] = array_values(array_filter($data['equipment'], fn($row) => isset($engineerScope['equipment'][(int)$row['id']])));
    $data['logs'] = array_filter($data['logs'], fn($log) => isset($engineerScope['equipment'][(int)$log['equipment_id']]));
    $data['qa_reviews'] = array_filter($data['qa_reviews'] ?? [], fn($review) => isset($engineerScope['equipment'][(int)($review['log']['equipment_id'] ?? 0)]));
    $data['aux_information'] = array_values(array_filter($data['aux_information'], fn($row) => isset($engineerScope['aux'][(int)$row['id']])));
    $data['checklist_templates'] = array_values(array_filter($data['checklist_templates'], fn($template) => isset($engineerScope['templates'][(int)$template['id']])));
    $data['procedures'] = array_intersect_key($data['procedures'] ?? [], $engineerScope['procedures']);
}
$calendarMachines = array_map(fn($eq) => calendarEquipment($eq, $calendarYear), $data['equipment']);
$completed=[];
foreach ($data['logs'] as $log) if ((int)($log['year']??APP_YEAR)===$calendarYear) $completed[$log['equipment_id'].'-'.$log['week']]=true;
$currentWeek=$calendarYear===$currentIsoYear ? (int)date('W') : 0;
$selectedWeek=max(1,min($weekCount,(int)($_GET['ww']??($calendarYear<$currentIsoYear?$weekCount:$currentWeek))));
$requestedView=(string)($_GET['view']??'dashboard');
$canConfigure = $isAdministrator;
$availableViews = ['manage', 'profile', 'records', 'completed', 'procedure', 'user_manual', 'about'];
if ($canViewMaintenanceLibrary) $availableViews = array_merge($availableViews, ['aux', 'checklists', 'kpi']);
if ($canManageMachines) $availableViews[] = 'ng_findings';
if ($isAdministrator) $availableViews = array_merge($availableViews, ['admin', 'configuration']);
$view = in_array($requestedView, $availableViews, true) ? $requestedView : 'dashboard';
$scheduled=$done=$overdue=0;
foreach ($calendarMachines as $eq) foreach ($eq['schedule'] as $i=>$f) if ($f!=='') {
    $scheduled++; $key=$eq['id'].'-'.($i+1);
    if (isset($completed[$key])) $done++; elseif (!empty($eq['due_dates'][$i]) && $eq['due_dates'][$i]<date('Y-m-d')
        && !hasPmOverdueOverride($calendarYear, $i+1, $eq['due_dates'][$i], date('Y-m-d'))) $overdue++;
}
if ($view === 'kpi') {
    $kpiMetrics = ['callback'=>['Callback rate','#ae5b08'], 'overdue'=>['Overdue rate','#b3242d'], 'completion'=>['Completion rate','#16814d']];
    $kpiActualMetrics = $kpiMetrics;
    $kpiMetrics['simulation'] = ['Simulated completion rate','#176d76'];
    $kpiFrequencies = ['W'=>'Weekly', 'M'=>'Monthly', 'Q'=>'Quarterly', 'H'=>'Semi-annual', 'A'=>'Annual'];
    $kpiPeriods = ['weekly'=>'Weekly', 'monthly'=>'Monthly', 'quarterly'=>'Quarterly', 'yearly'=>'Yearly'];
    $kpiFrequency = (string)($_GET['kpi_frequency'] ?? '');
    if (!isset($kpiFrequencies[$kpiFrequency])) $kpiFrequency = '';
    $kpiStartWeek = max(1, min($weekCount, (int)($_GET['kpi_start_ww'] ?? 1)));
    $kpiEndWeek = max($kpiStartWeek, min($weekCount, (int)($_GET['kpi_end_ww'] ?? $weekCount)));
    $kpiTrendPeriod = (string)($_GET['kpi_trend_period'] ?? 'monthly');
    if (!isset($kpiPeriods[$kpiTrendPeriod])) $kpiTrendPeriod = 'monthly';
    $kpiMetric = (string)($_GET['kpi_metric'] ?? 'all');
    if (!isset($kpiMetrics[$kpiMetric])) $kpiMetric = 'all';
    $kpiShown = $kpiMetric === 'all' ? $kpiActualMetrics : [$kpiMetric=>$kpiMetrics[$kpiMetric]];
    $kpiGoals = [];
    foreach ($kpiMetrics as $metric => $definition) {
        $rawGoal = $_GET['kpi_goal_'.$metric] ?? '';
        $goal = is_string($rawGoal) && $rawGoal !== ''
            ? filter_var($rawGoal, FILTER_VALIDATE_FLOAT) : false;
        $kpiGoals[$metric] = $goal !== false && $goal >= 0 && $goal <= 100 ? (float)$goal : null;
    }
    $kpiToday = date('Y-m-d');

    $kpiLogs = $kpiActiveCallbacks = [];
    foreach ($data['logs'] as $log) {
        if ((int)($log['year'] ?? APP_YEAR) !== $calendarYear) continue;
        $kpiLogs[(int)$log['equipment_id'].'-'.(int)$log['week']] = $log;
    }
    foreach ($data['qa_reviews'] ?? [] as $key => $review) {
        if (($review['type'] ?? '') === 'callback' && in_array($review['status'] ?? '', ['pending', 'returned'], true)) {
            $kpiActiveCallbacks[$key] = $review;
        }
    }

    $kpiEmpty = ['eligible'=>0, 'completion'=>0, 'overdue'=>0, 'callback'=>0, 'simulation'=>0];
    $kpiTotals = $kpiEmpty;
    $kpiBuckets = $kpiOverdueItems = $kpiCallbackItems = $kpiCompletionItems = [];
    foreach ($calendarMachines as $eq) {
        for ($week = $kpiStartWeek; $week <= $kpiEndWeek; $week++) {
            [$frequency, $dueDate] = pmScheduleOccurrence($eq, $calendarYear, $week);
            if ($frequency === '' || $dueDate === '' || ($kpiFrequency !== '' && $frequency !== $kpiFrequency)) continue;
            $key = (int)$eq['id'].'-'.$week;
            $log = $kpiLogs[$key] ?? null;
            if ($dueDate > $kpiToday && !$log) continue;
            $month = $dueDate < $calendarYear.'-01-01' ? 1 : ($dueDate > $calendarYear.'-12-31' ? 12 : (int)substr($dueDate, 5, 2));
            $bucket = match ($kpiTrendPeriod) {
                'weekly' => $week,
                'quarterly' => intdiv($month-1, 3)+1,
                'yearly' => $calendarYear,
                default => $month,
            };
            $kpiBuckets[$bucket] ??= $kpiEmpty;
            $kpiBuckets[$bucket]['eligible']++;
            $kpiTotals['eligible']++;
            $kpiBuckets[$bucket]['simulation']++;
            $kpiTotals['simulation']++;
            $row = ['id'=>(int)$eq['id'], 'name'=>$eq['name'], 'code'=>$eq['code'], 'week'=>$week, 'due_date'=>$dueDate, 'frequency'=>$frequency];
            if (!$log) {
                if ($dueDate < $kpiToday && !hasPmOverdueOverride($calendarYear, $week, $dueDate, $kpiToday)) {
                    $kpiBuckets[$bucket]['overdue']++;
                    $kpiTotals['overdue']++;
                    $kpiOverdueItems[] = $row;
                }
                continue;
            }
            $kpiBuckets[$bucket]['completion']++;
            $kpiTotals['completion']++;
            $kpiCompletionItems[] = $row + ['completed_on'=>(string)($log['completed_on'] ?? ''), 'technician'=>(string)($log['technician'] ?? ''), 'remarks'=>(string)($log['remarks'] ?? '')];
            $callbackHistory = $log['callback_history'] ?? [];
            $activeCallback = $kpiActiveCallbacks[callbackReviewKey($log)] ?? null;
            if (!$callbackHistory && !$activeCallback) continue;
            $kpiBuckets[$bucket]['callback']++;
            $kpiTotals['callback']++;
            if ($calendarYear === 2026 && str_starts_with($dueDate, '2026-11-')) {
                $kpiBuckets[$bucket]['simulation']--;
                $kpiTotals['simulation']--;
            }
            foreach ($callbackHistory as $callback) {
                $kpiCallbackItems[] = $row + [
                    'callback_no'=>'#'.(int)($callback['callback_no'] ?? 0), 'updated_at'=>(string)($callback['updated_at'] ?? ''),
                    'updated_by'=>(string)($callback['updated_by'] ?? ''), 'remarks'=>(string)($callback['action_remarks'] ?? ''),
                ];
            }
            if ($activeCallback) {
                $submission = $activeCallback['log'] ?? [];
                $label = ($activeCallback['status'] ?? '') === 'pending' && !empty($activeCallback['maintenance_completed'])
                    ? 'Pending QA' : 'Action required';
                $kpiCallbackItems[] = $row + [
                    'callback_no'=>$label, 'updated_at'=>(string)($submission['created_at'] ?? ''),
                    'updated_by'=>(string)($submission['technician'] ?? ''), 'remarks'=>(string)($submission['remarks'] ?? ''),
                ];
            }
        }
    }
    ksort($kpiBuckets);
    usort($kpiOverdueItems, fn($a,$b) => strcmp($a['due_date'], $b['due_date']));
    usort($kpiCallbackItems, fn($a,$b) => strcmp($b['updated_at'], $a['updated_at']));
    usort($kpiCompletionItems, fn($a,$b) => strcmp($b['completed_on'], $a['completed_on']));
    $kpiDenominator = fn(array $counts, string $metric): int => $counts[$metric === 'callback' ? 'completion' : 'eligible'];
    $kpiRate = static function (array $counts, string $metric) use ($kpiDenominator): ?float {
        $denominator = $kpiDenominator($counts, $metric);
        return $denominator ? 100*$counts[$metric]/$denominator : null;
    };
    $kpiFormatRate = fn(?float $rate): string => $rate === null ? '—' : number_format($rate, 1).'%';
    $kpiBucketLabel = fn(int $bucket): string => match ($kpiTrendPeriod) {
        'weekly' => sprintf('WW%02d', $bucket), 'quarterly' => 'Q'.$bucket,
        'yearly' => (string)$bucket, default => date('M', mktime(0,0,0,$bucket,1)),
    };
}
$dueItems=[];
$dashboardCallbackItems=[];
// Callback submissions belong to an already completed PM log, so list them separately
// from the weekly due schedule instead of hiding them behind the completed-log check.
foreach (($data['qa_reviews'] ?? []) as $callbackKey => $callbackReview) {
    if (($callbackReview['type'] ?? '') !== 'callback'
        || !in_array(($callbackReview['status'] ?? ''), ['pending', 'returned'], true)) continue;
    $callbackLog = $callbackReview['log'] ?? [];
    $callbackEquipmentId = (int)($callbackLog['equipment_id'] ?? 0);
    $callbackEquipment = null;
    foreach ($calendarMachines as $candidateEquipment) {
        if ((int)$candidateEquipment['id'] === $callbackEquipmentId) { $callbackEquipment = $candidateEquipment; break; }
    }
    if (!$callbackEquipment) continue;
    $dashboardCallbackItems[] = [
        'key' => (string)$callbackKey,
        'equipment_id' => $callbackEquipmentId,
        'name' => (string)($callbackEquipment['name'] ?? $callbackLog['equipment_code'] ?? 'Machine'),
        'code' => (string)($callbackLog['equipment_code'] ?? $callbackEquipment['code'] ?? ''),
        'year' => (int)($callbackLog['year'] ?? $calendarYear),
        'week' => (int)($callbackLog['week'] ?? 0),
        'frequency' => (string)($callbackLog['frequency'] ?? ''),
        'status' => 'CALLBACK',
        'qa_status' => (($callbackReview['status'] ?? '') === 'pending' && empty($callbackReview['maintenance_completed'])) ? 'returned' : (string)$callbackReview['status'],
        'submitted_by' => (string)($callbackLog['technician'] ?? ''),
        'submitted_at' => (string)($callbackLog['created_at'] ?? ''),
        'remarks' => (string)($callbackLog['remarks'] ?? ''),
        'qa_comment' => (string)($callbackReview['review']['comment'] ?? ''),
    ];
}
// QA Return for Correction items use the same priority-workflow table and
// the same PM Completion Log Sheet as callback tasks. They remain ordinary
// PM submissions (no callback_key) so complete_pm resubmits them for QA review.
foreach (($data['qa_reviews'] ?? []) as $returnedKey => $returnedReview) {
    if (($returnedReview['type'] ?? '') === 'callback' || ($returnedReview['status'] ?? '') !== 'returned') continue;
    $returnedLog = $returnedReview['log'] ?? [];
    $returnedEquipmentId = (int)($returnedLog['equipment_id'] ?? 0);
    $returnedEquipment = null;
    foreach ($calendarMachines as $candidateEquipment) {
        if ((int)$candidateEquipment['id'] === $returnedEquipmentId) { $returnedEquipment = $candidateEquipment; break; }
    }
    if (!$returnedEquipment) continue;
    $dashboardCallbackItems[] = [
        'key' => (string)$returnedKey,
        'equipment_id' => $returnedEquipmentId,
        'name' => (string)($returnedEquipment['name'] ?? $returnedLog['equipment_code'] ?? 'Machine'),
        'code' => (string)($returnedLog['equipment_code'] ?? $returnedEquipment['code'] ?? ''),
        'year' => (int)($returnedLog['year'] ?? $calendarYear),
        'week' => (int)($returnedLog['week'] ?? 0),
        'frequency' => (string)($returnedLog['frequency'] ?? ''),
        'status' => 'RETURNED_PM',
        'qa_status' => 'returned',
        'submitted_by' => (string)($returnedLog['technician'] ?? ''),
        'submitted_at' => (string)($returnedLog['created_at'] ?? ''),
        'remarks' => (string)($returnedLog['remarks'] ?? ''),
        'qa_comment' => (string)($returnedReview['review']['comment'] ?? ''),
        'is_returned_pm' => true,
    ];
}
usort($dashboardCallbackItems, fn($a,$b)=>strcmp($b['submitted_at'],$a['submitted_at']));
$scheduledThisWeek=0; $completedThisWeek=0;
// Keep every item in the priority correction table out of the routine PM Due List.
// Match by equipment, year and work week so callback/returned items are not duplicated.
$priorityCorrectionKeys = [];
foreach ($dashboardCallbackItems as $priorityItem) {
    $priorityCorrectionKeys[(int)$priorityItem['year'].'|'.(int)$priorityItem['equipment_id'].'|'.(int)$priorityItem['week']] = true;
}
foreach ($calendarMachines as $eq) {
    [$frequency, $dueDate] = pmScheduleOccurrence($eq, $calendarYear, $selectedWeek);
    if ($dueDate==='' || $frequency==='') continue;
    $scheduledThisWeek++;
    $key=$eq['id'].'-'.$selectedWeek;
    if (isset($completed[$key])) { $completedThisWeek++; continue; }
    if (isset($priorityCorrectionKeys[$calendarYear.'|'.(int)$eq['id'].'|'.$selectedWeek])) continue;
    $dueItems[]=[
        'id'=>$eq['id'], 'name'=>$eq['name'], 'code'=>$eq['code'],
        'frequency'=>$frequency, 'completed'=>false,
        'due_date'=>$dueDate, 'week'=>$selectedWeek,
        'overdue_override'=>hasPmOverdueOverride($calendarYear, $selectedWeek, $dueDate, date('Y-m-d')),
        'qa_review'=>$data['qa_reviews'][$calendarYear.'-'.$eq['id'].'-'.$selectedWeek]??null
    ];
}
// Priority correction items are intentionally rendered only in their dedicated table.
usort($dueItems,fn($a,$b)=>strcmp($a['due_date'],$b['due_date']));
$dueThisWeek=count($dueItems);
$selectedOverdue=count(array_filter($dueItems,fn($item)=>empty($item['overdue_override']) && $item['due_date']<date('Y-m-d')));
$selectedWeekStart=(new DateTimeImmutable())->setISODate($calendarYear,$selectedWeek);
$selectedWeekEnd=$selectedWeekStart->modify('+6 days');
$latestChecklists = [];
if (in_array($view, ['completed', 'records'], true)) {
    foreach ($data['logs'] as $historicalLog) {
        if (empty($historicalLog['checklist']) || !is_array($historicalLog['checklist'])) continue;
        $key = (int)($historicalLog['equipment_id'] ?? 0).':'.(string)($historicalLog['frequency'] ?? '');
        $workDate = (string)($historicalLog['completed_on'] ?? '');
        $createdAt = (string)($historicalLog['created_at'] ?? '');
        $sortKey = [$workDate, $createdAt];
        if (isset($latestChecklists[$key]) && $sortKey <= $latestChecklists[$key]['sort_key']) continue;
        $latestChecklists[$key] = [
            'checklist' => $historicalLog['checklist'],
            'year' => (int)($historicalLog['year'] ?? APP_YEAR),
            'week' => (int)($historicalLog['week'] ?? 0),
            'sort_key' => $sortKey,
        ];
    }
}
// Finalized PM logs for the selected calendar year.
// QA submissions still awaiting review live in qa_reviews and are intentionally excluded.
if ($view === 'completed') {
    $completedPmItems = [];
    $completedEquipmentById = [];
    foreach ($calendarMachines as $completedEquipment) $completedEquipmentById[(int)$completedEquipment['id']] = $completedEquipment;
    foreach (($data['logs'] ?? []) as $completedLogIndex => $completedLog) {
        if ((int)($completedLog['year'] ?? APP_YEAR) !== $calendarYear) continue;
        $completedEquipment = $completedEquipmentById[(int)($completedLog['equipment_id'] ?? 0)] ?? null;
        [, $scheduledDueDate] = $completedEquipment
            ? pmScheduleOccurrence($completedEquipment, $calendarYear, (int)($completedLog['week'] ?? 0))
            : ['', ''];
        $completedPmItems[] = [
            'scheduled_due_date' => $scheduledDueDate,
            'log_index' => (int)$completedLogIndex,
            'log' => $completedLog,
            'name' => (string)($completedEquipment['name'] ?? $completedLog['equipment_code'] ?? 'Machine'),
            'code' => (string)($completedLog['equipment_code'] ?? $completedEquipment['code'] ?? ''),
        ];
    }
    usort($completedPmItems, fn($a,$b) => strcmp((string)($b['log']['created_at'] ?? ''), (string)($a['log']['created_at'] ?? '')));
}

$recordEquipmentId=max(0,(int)($_GET['equipment_id']??0));
$recordWorkWeek=max(0,min($weekCount,(int)($_GET['record_ww']??0)));
$recordSearchSubmitted=$view==='records' && array_key_exists('equipment_id',$_GET) && array_key_exists('record_ww',$_GET);
$historicalMissingRecords = [];
if ($view === 'records' && !$recordSearchSubmitted) {
    $monthStart = date('Y-m-01');
    foreach ($calendarMachines as $machine) {
        for ($week = 1; $week <= $weekCount; $week++) {
            [$frequency, $dueDate] = pmScheduleOccurrence($machine, $calendarYear, $week);
            if ($frequency === '' || $dueDate === '' || $dueDate >= $monthStart
                || isset($completed[$machine['id'].'-'.$week])) continue;
            $historicalMissingRecords[] = [
                'id' => (int)$machine['id'],
                'code' => $machine['code'],
                'name' => $machine['name'],
                'week' => $week,
                'frequency' => $frequency,
                'due_date' => $dueDate,
            ];
        }
    }
    usort($historicalMissingRecords, fn($a, $b) =>
        strcmp($b['due_date'], $a['due_date']) ?: strnatcasecmp($a['code'], $b['code']));
}
$recordEquipment=null; $recordLogs=[]; $recordFrequency=''; $recordDueDate='';
if ($recordEquipmentId>0 && $recordWorkWeek>0) {
    foreach ($calendarMachines as $eq) if ((int)$eq['id']===$recordEquipmentId) { $recordEquipment=$eq; break; }
    if ($recordEquipment) {
        [$recordFrequency, $recordDueDate] = pmScheduleOccurrence($recordEquipment, $calendarYear, $recordWorkWeek);
        foreach ($data['logs'] as $logIndex=>$log) if ((int)($log['year']??APP_YEAR)===$calendarYear && (int)($log['equipment_id']??0)===$recordEquipmentId && (int)($log['week']??0)===$recordWorkWeek) { $log['_record_index']=$logIndex; $recordLogs[]=$log; }
        usort($recordLogs,fn($a,$b)=>strcmp((string)($b['created_at']??''),(string)($a['created_at']??'')));
    }
}
$auxMachineIds=[]; $auxMachineNames=[]; $auxCategories=[]; $auxModelNumbers=[]; $checklistViewModels=[]; $equipmentModelMap=[]; $checklistSelectOptions=[];
foreach (($data['aux_information']??[]) as $auxFilterRow) {
    $auxValues=normalizeAuxInformationRow(is_array($auxFilterRow['values']??null)?$auxFilterRow['values']:[]);
    if ($auxValues[0]!=='') $auxMachineIds[$auxValues[0]]=$auxValues[0];
    if ($auxValues[1]!=='') $auxMachineNames[$auxValues[1]]=$auxValues[1];
    if ($auxValues[4]!=='') $auxCategories[$auxValues[4]]=$auxValues[4];
    if ($auxValues[7]!=='') {
        $auxModelNumbers[$auxValues[7]]=$auxValues[7];
    }
    if ($view === 'checklists') {
        $viewModel = normalizedMachineId($auxValues[0]) === 'UVL-001'
            ? checklistPrefixModelMap()['UVL'] : $auxValues[7];
        if ($viewModel !== '') $checklistViewModels[$viewModel] = $viewModel;
        if ($viewModel !== '' || $auxValues[7] !== '') {
            $checklistSelectOptions[]=['category'=>$auxValues[4], 'machine'=>$auxValues[1],
                'model'=>$auxValues[7], 'view_model'=>$viewModel, 'code'=>$auxValues[0]];
        }
    }
    if ($auxValues[0]!=='' && $auxValues[7]!=='') $equipmentModelMap[strtolower(normalizedMachineId($auxValues[0]))]=$auxValues[7];
}
natcasesort($auxMachineIds); natcasesort($auxMachineNames); natcasesort($auxCategories); natcasesort($auxModelNumbers);
$checklistModelNumber = trim((string)($_GET['model_number'] ?? ''));
$checklistMachineId = $view === 'checklists' && is_string($_GET['checklist_machine_id'] ?? null)
    ? ($_GET['checklist_machine_id']) : '';
if (!isset($auxMachineIds[$checklistMachineId])) $checklistMachineId = '';
if ($checklistMachineId !== '') {
    $matchingModels = array_values(array_unique(array_column(array_filter($checklistSelectOptions,
        fn($option) => $option['code'] === $checklistMachineId
            && (($_GET['checklist_category'] ?? '') === '' || $option['category'] === $_GET['checklist_category'])
            && (($_GET['checklist_machine'] ?? '') === '' || $option['machine'] === $_GET['checklist_machine'])
    ), 'view_model')));
    if (!in_array($checklistModelNumber, $matchingModels, true)) {
        $checklistModelNumber = count($matchingModels) === 1 ? $matchingModels[0] : '';
    }
}
$selectedChecklistTemplate = $checklistModelNumber !== '' ? findChecklistTemplateByModel($data, $checklistModelNumber) : null;
$monthDays = $monthOccurrences = $dailyPmCount = $monthWeekSpans = [];
$monthTitle = '';
if ($view === 'manage' && $scheduleMonth) {
    $firstDay = new DateTimeImmutable(sprintf('%04d-%02d-01', $calendarYear, $scheduleMonth));
    $monthTitle = $firstDay->format('F Y');
    $day = $firstDay;
    for ($dayNumber=1; $dayNumber<=(int)$firstDay->format('t'); $dayNumber++, $day=$day->modify('+1 day')) {
        $date = $day->format('Y-m-d');
        $monthDays[$date] = $day;
        $weekKey = $day->format('o-W');
        if (!isset($monthWeekSpans[$weekKey])) {
            $monthWeekSpans[$weekKey] = ['week'=>$day->format('W'), 'year'=>$day->format('o'), 'days'=>0];
        }
        $monthWeekSpans[$weekKey]['days']++;
        $dailyPmCount[$date] = 0;
    }
    $monthWeeks = [];
    foreach ($monthDays as $day) {
        $isoYear = (int)$day->format('o');
        if (in_array($isoYear, PM_CALENDAR_YEARS, true)) $monthWeeks[$isoYear][(int)$day->format('W')] = true;
    }
    foreach ($data['equipment'] as $equipment) {
        $id = $equipment['id'];
        foreach ($monthWeeks as $isoYear => $weeks) {
            $plan = calendarEquipment($equipment, $isoYear);
            foreach (array_keys($weeks) as $week) {
                [$frequency, $date] = pmScheduleOccurrence($plan, $isoYear, $week);
                if ($frequency === '' || !isset($monthDays[$date])) continue;
                if (!isset($monthOccurrences[$id][$date])) $dailyPmCount[$date]++;
                $monthOccurrences[$id][$date] = ['frequency'=>$frequency, 'year'=>$isoYear, 'week'=>$week];
            }
        }
    }
    foreach ($data['logs'] as $log) {
        $logYear = (int)($log['year'] ?? APP_YEAR);
        if (isset($monthWeeks[$logYear][(int)$log['week']])) {
            $monthCompleted[$logYear][$log['equipment_id'].'-'.$log['week']] = true;
        }
    }
}
$calendarWeeks=[]; $calendarMonths=[]; $calendarQuarters=[];
for ($calendarWeek=1;$calendarWeek<=$weekCount;$calendarWeek++) {
    $weekStart=(new DateTimeImmutable())->setISODate($calendarYear,$calendarWeek);
    $representativeDate=$weekStart->modify('+3 days'); // Thursday assigns cross-month weeks consistently.
    $monthKey=$representativeDate->format('Y-m'); $monthLabel=strtoupper($representativeDate->format('F'));
    $quarterNumber=(int)ceil(((int)$representativeDate->format('n'))/3); $quarterKey=$representativeDate->format('Y').'-Q'.$quarterNumber;
    $calendarWeeks[]=['week'=>$calendarWeek,'start'=>$weekStart,'month_key'=>$monthKey,'quarter_key'=>$quarterKey];
    if (!$calendarMonths || $calendarMonths[count($calendarMonths)-1]['key']!==$monthKey) $calendarMonths[]=['key'=>$monthKey,'label'=>$monthLabel,'span'=>1];
    else $calendarMonths[count($calendarMonths)-1]['span']++;
    if (!$calendarQuarters || $calendarQuarters[count($calendarQuarters)-1]['key']!==$quarterKey) $calendarQuarters[]=['key'=>$quarterKey,'label'=>['1st QUARTER','2nd QUARTER','3rd QUARTER','4th QUARTER'][$quarterNumber-1],'span'=>1];
    else $calendarQuarters[count($calendarQuarters)-1]['span']++;
}
$flash=$_SESSION['flash']??''; unset($_SESSION['flash']);
?>
<?php
ob_start(static function (string $html): string {
    $token = htmlspecialchars((string)($_SESSION['csrf_token'] ?? ''), ENT_QUOTES, 'UTF-8');
    $html = preg_replace('/<head([^>]*)>/i', '<head$1><meta name="csrf-token" content="' . $token . '">', $html, 1) ?? $html;
    $html = preg_replace_callback('/<form\b(?=[^>]*\bmethod="post")[^>]*>/i', static function ($match) use ($token) {
        return $match[0] . '<input type="hidden" name="_csrf" value="' . $token . '">';
    }, $html) ?? $html;
    return $html;
});
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Preventive Maintenance Electronic System</title>
<style>
.user-stations{min-width:0;margin:0;padding:8px 10px;border:1px solid #cfbfc0;border-radius:6px}
.user-stations legend{font-weight:600}
.user-stations label{display:inline-flex;align-items:center;gap:4px;margin:3px 10px 3px 0;white-space:nowrap}
.user-stations input[type=checkbox]{width:auto;margin:0}
.station-editor summary{cursor:pointer;color:var(--blue);margin-top:4px}
.station-editor form{min-width:145px;margin-top:6px}
.station-editor button{margin-top:6px}
:root{--navy:#5f171c;--blue:#a5262e;--light:#f8eeee;--green:#287a4b;--red:#b3262e;--amber:#c87612;--text:#352a2b}
*{box-sizing:border-box} body{margin:0;font:14px Arial,sans-serif;background:#f7f5f4;color:var(--text)}
.app-sidebar{position:fixed;inset:0 auto 0 0;width:270px;background:linear-gradient(180deg,#68191e,#8f2028);color:#fff;display:flex;flex-direction:column;padding:22px 16px;z-index:100;box-shadow:4px 0 18px #35101424;overflow-y:auto}.sidebar-user{display:flex;align-items:center;gap:11px;padding:4px 6px 20px;border-bottom:1px solid #ffffff35}.sidebar-user .avatar{width:48px;height:48px;flex:0 0 48px}.account-info{text-align:left;min-width:0}.account-info b,.account-info small{display:block;overflow-wrap:anywhere}.account-info small{opacity:.8;margin-top:4px}.sidebar-links{display:flex;flex-direction:column;gap:6px;padding-top:18px}.sidebar-links a{display:block;text-decoration:none;color:#fff;padding:11px 13px;border-radius:8px;font-weight:600}.sidebar-links a:hover{background:#ffffff1c}.sidebar-links a.active{background:#fff;color:#68191e}.sidebar-links .kpi-menu{background:#b3242d;color:#fff;border:1px solid #d85b61}.sidebar-links .kpi-menu.active{background:#fff;color:#68191e}.sidebar-logout{margin-top:auto;padding-top:20px}.sidebar-logout form{margin:0}.sidebar-logout button{width:100%;background:#fff;color:#68191e;border:0}.app-main{margin-left:270px;min-width:0}.app-heading{background:#fff;padding:20px 28px;border-bottom:1px solid #eadede}.app-heading h1{margin:0 0 5px;color:#5f171c;font-size:24px}.app-heading p{margin:0;color:#76696a}.wrap{max-width:1600px;margin:auto;padding:20px}.avatar{width:44px;height:44px;border-radius:50%;object-fit:cover;border:2px solid #fff}.approval-photo{width:58px;height:58px;border-radius:8px;object-fit:cover;border:1px solid #cfbfc0}
.wrap{max-width:1600px;margin:auto;padding:20px}.cards{display:grid;grid-template-columns:repeat(4,minmax(150px,1fr));gap:12px;margin-bottom:16px}
.card,.panel{background:#fff;border-radius:10px;box-shadow:0 2px 12px #5f171c14}.card{padding:16px;border-left:5px solid var(--blue)}.card b{font-size:25px;display:block;margin-top:5px}
.login-page{min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background-color:#eee8e7;background-image:linear-gradient(#a5262e0a 1px,transparent 1px),linear-gradient(90deg,#a5262e0a 1px,transparent 1px),radial-gradient(circle at 15% 20%,#a5262e18 0 2px,transparent 3px),radial-gradient(circle at 85% 75%,#a5262e18 0 2px,transparent 3px);background-size:34px 34px,34px 34px,90px 90px,110px 110px}.login-card{position:relative;isolation:isolate;overflow:hidden;width:min(500px,100%);background:#fffffff5;border-radius:18px;padding:34px 46px 40px;border-top:8px solid var(--blue);box-shadow:0 20px 55px #5f171c2e,8px 8px 0 #dccbcc}.login-card:before{content:"KAYNES\A SEMICON";white-space:pre;position:absolute;z-index:-2;top:86px;left:50%;transform:translateX(-50%);text-align:center;font-weight:900;font-size:66px;line-height:.86;letter-spacing:8px;color:#a5262e0a}.login-card:after{content:"";position:absolute;z-index:-1;inset:0;background:linear-gradient(135deg,transparent 0 72%,#a5262e08 72% 73%,transparent 73%),linear-gradient(45deg,transparent 0 82%,#a5262e08 82% 83%,transparent 83%);pointer-events:none}.brand-lockup{text-align:center;margin-bottom:25px}.brand-name{color:#a5262e;font-weight:900;font-size:27px;letter-spacing:3px}.brand-name span{display:block;font-size:13px;letter-spacing:8px;margin:3px 0 13px}.industry-tag{display:inline-block;padding:5px 11px;border:1px solid #d9b9bb;border-radius:20px;color:#765e60;font-size:10px;font-weight:700;letter-spacing:1.2px}.login-card h1{text-align:center;color:var(--navy);font-size:26px;margin:0 0 28px}.login-card .field{margin-bottom:20px;font-size:16px;font-weight:700}.login-card input{height:56px;font-size:16px;padding:12px 16px;background:#ffffffd9}.login-card .login-submit{width:100%;height:52px;font-size:16px}.signup-area{text-align:center;border-top:1px solid #eadcdd;margin-top:24px;padding-top:22px}.signup-area p{color:#765e60;margin:0 0 12px}.signup-area button{width:100%;background:#765e60}
.toolbar{display:flex;gap:9px;align-items:center;flex-wrap:wrap;margin-bottom:12px}.btn,button{border:0;border-radius:6px;padding:9px 13px;background:var(--blue);color:#fff;cursor:pointer;font-weight:600}.btn.secondary{background:#765e60}.btn.danger{background:#d0383e}
.nav{display:flex;gap:8px;margin-bottom:16px;flex-wrap:wrap;overflow:visible}.nav a{text-decoration:none;flex:0 0 auto}.nav .active{background:var(--navy)}.nav .kpi-menu{background:#b3242d;color:#fff;border:2px solid #b3242d}.nav .kpi-menu.active{background:#68191e;border-color:#68191e}
.due-table{width:100%;min-width:820px;font-size:14px}.due-table th{position:static;background:var(--navy);color:#fff}.due-table td{text-align:left;padding:12px}.due-date-form{display:flex;align-items:center;gap:6px;margin:0}.due-date-form input{width:145px}.badge{display:inline-block;padding:5px 10px;border-radius:20px;color:#fff;font-weight:700}.status-due{background:var(--red)}.status-done{background:var(--green)}.pm-warning-row td,.pm-upcoming-row td{background:#fff6bf}.status-warning{background:#d69400;color:#211700}.status-overdue{background:#b4232a}.pm-upcoming-row td{animation:pmAdvanceBlink 1s steps(2,start) infinite}.status-alarm{animation:pmBadgeBlink 1s steps(2,start) infinite}.sound-alarm-on{background:#168454!important}.sound-alarm-alert{background:#b4232a!important;box-shadow:0 0 0 3px #ffd84d}@keyframes pmAdvanceBlink{50%{background:#ffd84d}}@keyframes pmBadgeBlink{50%{opacity:.35;box-shadow:0 0 0 4px #ffd84d}}@media(prefers-reduced-motion:reduce){.pm-upcoming-row td,.status-alarm{animation:none}.status-alarm{box-shadow:0 0 0 3px #ffd84d}}
input,select,textarea{border:1px solid #cfbfc0;border-radius:6px;padding:8px;background:#fff}input:focus,select:focus,textarea:focus{outline:2px solid #dca4a7;border-color:var(--blue)}.search{min-width:250px}.panel{padding:14px}.table-wrap{overflow:auto;max-height:68vh;border:1px solid #dfd2d3;border-radius:7px}
table{border-collapse:separate;border-spacing:0;min-width:2400px;width:100%;font-size:12px}th,td{border-right:1px solid #e5d9da;border-bottom:1px solid #e5d9da;text-align:center;padding:6px;white-space:nowrap}thead th{position:sticky;top:0;background:var(--navy);color:#fff;z-index:3}.sticky{position:sticky;left:0;background:#fff;z-index:2}.sticky2{position:sticky;left:45px;background:#fff;z-index:2;text-align:left;min-width:245px}.sticky3{position:sticky;left:290px;background:#fff;z-index:2;min-width:92px}thead .sticky,thead .sticky2,thead .sticky3{z-index:5;background:var(--navy)}
.schedule-calendar{width:100%;min-width:2400px;table-layout:fixed;font-size:12px}.schedule-calendar thead th{border-color:#8f5559;padding:4px}.schedule-calendar .calendar-quarter{top:0;height:27px;background:#5f171c;font-size:11px;letter-spacing:.2px}.schedule-calendar .calendar-month{top:27px;height:25px;background:#7f1d24;font-size:10px}.schedule-calendar .calendar-week{top:52px;height:44px;background:#a5262e;width:38px;min-width:38px;padding:3px 1px;font-size:10px;overflow:hidden}.schedule-calendar .calendar-week small{display:block;font-size:8px;margin-top:3px;font-weight:400;line-height:1}.schedule-calendar thead .calendar-fixed{top:0;vertical-align:middle}.schedule-calendar .sticky{left:0;width:45px;min-width:45px;padding:4px}.schedule-calendar .sticky2{left:45px;width:245px;min-width:245px;max-width:245px;padding:5px 8px;overflow:hidden;text-overflow:ellipsis}.schedule-calendar .sticky3{left:290px;width:92px;min-width:92px;max-width:92px;padding:5px;overflow:hidden;text-overflow:ellipsis}.annual-schedule .annual-actions{width:105px;min-width:105px}.schedule-calendar tbody tr:nth-child(even) td{background:#fcf8f8}.schedule-calendar tbody tr:hover td{background:#fff4dc}.schedule-calendar tbody tr:hover .sticky,.schedule-calendar tbody tr:hover .sticky2,.schedule-calendar tbody tr:hover .sticky3{background:#fff4dc}.schedule-calendar td{height:46px;padding:3px}.schedule-calendar .freq{width:32px;height:34px;padding:0;line-height:1;border-radius:5px}.schedule-calendar .freq-code{font-weight:800;font-size:11px}.schedule-calendar .freq-date{display:none}.schedule-calendar .actions{gap:3px;justify-content:center}.schedule-calendar .actions .small{padding:5px 6px;font-size:10px}
.freq{display:inline-flex;align-items:center;justify-content:center;width:31px;height:29px;padding:0;border-radius:5px;color:#fff;font-size:11px}.f-W{background:#3b82f6}.f-M{background:#16a34a}.f-Q{background:#9333ea}.f-H{background:#e9820b}.f-A{background:#dc2626}.f-none{background:#e5eaf0;color:#778392}.done{outline:3px solid #19c37d;outline-offset:-3px}.overdue{box-shadow:inset 0 -4px #d72f2f}.today{background:#fff5c2!important;color:#17223a!important}.legend{display:flex;gap:13px;flex-wrap:wrap;margin:10px 0}.dot{display:inline-block;width:11px;height:11px;border-radius:3px;margin-right:4px}
.modal{display:none;position:fixed;inset:0;background:#3b0b0f99;z-index:20;align-items:center;justify-content:center;padding:14px}.modal.show{display:flex}.modal-box{width:min(520px,94vw);max-height:calc(100vh - 28px);overflow:auto;background:#fff;border-radius:12px;border-top:6px solid var(--blue);padding:20px}.modal-box h2{margin-top:0;color:var(--navy)}.grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px}.grid>*{min-width:0}.field{display:flex;flex-direction:column;gap:5px;min-width:0}.field>input:not([type=checkbox]),.field>select,.field>textarea{width:100%;min-width:0}.full{grid-column:1/-1}.flash{padding:11px 15px;background:#f8eeee;border:1px solid #dca4a7;color:#68191e;border-radius:7px;margin-bottom:12px}.actions{display:flex;gap:5px}.small{padding:5px 8px;font-size:11px}
#equipmentModal .modal-box{width:min(880px,96vw)}#equipmentModal fieldset{min-width:0;margin:0}.frequency-choices{display:grid;grid-template-columns:repeat(auto-fit,minmax(135px,1fr));gap:8px;margin:7px 0}.frequency-choices label{display:flex;align-items:center;gap:7px;padding:9px;border:1px solid #dfd2d3;border-radius:6px;background:#faf5f5;white-space:nowrap;min-width:0}
.record-meta{display:grid;grid-template-columns:repeat(4,minmax(160px,1fr));gap:10px;margin:14px 0}.record-meta>div{padding:10px;background:#faf5f5;border-left:3px solid var(--blue);white-space:normal}.record-checklist td{text-align:left;vertical-align:top}
.checklist-template .table-wrap{overflow-x:hidden}.blank-checklist-table{width:100%;min-width:0!important;table-layout:fixed}.blank-checklist-table th,.blank-checklist-table td{white-space:normal;vertical-align:top}.blank-checklist-table th:nth-child(1),.blank-checklist-table td:nth-child(1){width:5%;text-align:center}.blank-checklist-table th:nth-child(2),.blank-checklist-table td:nth-child(2){width:67%;text-align:justify;line-height:1.45;overflow-wrap:anywhere}.blank-checklist-table th:nth-child(3),.blank-checklist-table td:nth-child(3){width:13%;text-align:center}.blank-checklist-table th:nth-child(4),.blank-checklist-table td:nth-child(4){width:15%;text-align:center}.blank-checklist-table .actions{justify-content:center;flex-wrap:wrap}
@media(max-width:800px){.app-sidebar{position:relative;width:100%;min-height:0;padding:12px}.sidebar-user{padding-bottom:12px}.sidebar-links{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));padding-top:12px}.sidebar-links a{padding:9px}.sidebar-logout{padding-top:12px}.app-main{margin-left:0}.app-heading{padding:15px}.cards{grid-template-columns:1fr 1fr}.wrap{padding:10px}.grid{grid-template-columns:1fr}.full{grid-column:auto}}
@media print{header,.cards,.toolbar,.legend,.actions,.record-actions{display:none!important}.wrap,.panel{padding:0;box-shadow:none}.table-wrap{overflow:visible;max-height:none}table{font-size:8px;min-width:0}th,td{padding:2px}.sticky,.sticky2,.sticky3{position:static}.record-sheet{break-after:page}.record-meta{grid-template-columns:repeat(4,1fr)}}
/* Size the weekly columns directly rather than relying on merged header cells. */
.annual-schedule{width:<?=486+$weekCount*38+($canManageMachines?105:0)?>px;min-width:<?=486+$weekCount*38+($canManageMachines?105:0)?>px}
.annual-schedule .annual-number{width:45px}
.annual-schedule .annual-name{width:245px}
.annual-schedule .annual-id{width:92px}
.annual-schedule .annual-week{width:38px}
@media(max-width:700px){
 .annual-schedule .sticky,.annual-schedule .sticky2,.annual-schedule .sticky3,.annual-schedule .schedule-frequency{left:auto}
}
.monthly-schedule{min-width:calc(486px + <?=max(1,count($monthDays))?> * 35px);table-layout:fixed}
.monthly-schedule .month-no-column{width:45px}
.monthly-schedule .month-name-column{width:245px}
.monthly-schedule .month-code-column{width:92px}
.schedule-frequency-column,.schedule-calendar .schedule-frequency{width:104px;min-width:104px}
.schedule-calendar .schedule-frequency{position:sticky;left:382px;background:#fff;z-index:2;font-weight:700}
.schedule-calendar thead .schedule-frequency{background:var(--navy);z-index:5}
.monthly-schedule .month-day-column{width:35px}
.monthly-schedule .month-week{height:26px;background:#7f1d24}
.monthly-schedule .month-day{top:26px;height:42px;min-width:35px;background:#a5262e}
.monthly-schedule .month-day small{display:block;font-size:9px;font-weight:400;margin-top:2px}
.monthly-schedule .daily-count td,.monthly-schedule .daily-count th{position:sticky;top:68px;z-index:3;background:#f8e9df;color:#352a2b;font-weight:700}
.monthly-schedule .daily-count th{text-align:left;padding-left:10px;z-index:5}
.monthly-schedule .daily-count td.busy-day{background:#f6c8a4;color:#611b1b}
.monthly-schedule thead th.month-week:last-child,.monthly-schedule thead th.month-day:last-child{width:auto;min-width:0}.monthly-schedule tbody td:last-child{min-width:35px;width:35px}
.monthly-schedule thead th.sunday{background:#675459}
.monthly-schedule tbody tr td.sunday{background:#ede9e9}
.monthly-schedule td{height:34px}
.monthly-schedule .freq{width:25px;height:24px}
@media print{
 .monthly-schedule{min-width:0}
 .monthly-schedule .month-no-column{width:20px}
 .monthly-schedule .month-name-column{width:125px}
 .monthly-schedule .month-code-column{width:52px}
 .schedule-calendar .schedule-frequency,.schedule-frequency-column{position:static;width:60px;min-width:0}
 .monthly-schedule .month-day-column,.monthly-schedule .month-day,.monthly-schedule tbody td:last-child{min-width:0;width:auto}
 .monthly-schedule .month-day,.monthly-schedule .month-week{position:static}
 .monthly-schedule .sticky{width:20px;min-width:0}
 .monthly-schedule .sticky2{width:125px;min-width:0}
 .monthly-schedule .sticky3{width:52px;min-width:0}
 .monthly-schedule .freq{width:14px;height:14px;font-size:8px}
 .monthly-schedule .daily-count td,.monthly-schedule .daily-count th{position:static}
}
.about-page{max-width:1040px;margin:0 auto;display:grid;gap:16px}
.about-page h2{margin:0;color:var(--navy);font-size:clamp(24px,3vw,32px)}
.about-page .about-card{margin:0;padding:clamp(16px,3vw,26px);border:1px solid #e4d7d7}
.about-page h3{margin:0 0 12px;color:var(--navy);font-size:clamp(18px,2.2vw,24px)}
.about-page p{margin:0;line-height:1.55}
.about-details{margin:0}
.about-details div{display:grid;grid-template-columns:minmax(145px,1fr) 3fr;gap:18px;padding:11px 0;border-bottom:1px solid #ebdfdf}
.about-details div:last-child{border-bottom:0;padding-bottom:0}
.about-details dt{font-weight:700;color:var(--navy)}
.about-details dd{margin:0}
.about-steps{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px 28px;padding-left:24px;margin:0}
.about-steps li::marker{color:var(--navy);font-weight:700}
.about-steps strong{display:block;margin-bottom:4px}
.about-steps p{color:#544748}

@media(max-width:600px){.about-steps{grid-template-columns:1fr}.about-details div{grid-template-columns:1fr;gap:4px}}
.app-sidebar .sidebar-links a{display:flex;align-items:center;gap:11px;min-width:0}
.nav-icon{width:19px;height:19px;flex:0 0 19px}
.ng-table td{vertical-align:top}
.ng-table td:nth-child(4),.ng-table td:nth-child(5){white-space:pre-wrap;overflow-wrap:anywhere;min-width:155px}
</style></head><body>
<?php if(!$currentUser):?>
<main class="login-page"><section class="login-card"><div class="brand-lockup"><div class="brand-name">KAYNES<span>SEMICON</span></div></div><h1>🔐 Preventive Maintenance Electronic System</h1><?php if($flash):?><div class="flash"><?=e($flash)?></div><?php endif;?><form method="post"><input type="hidden" name="action" value="login"><label class="field">Employee No.<input name="employee_no" placeholder="Enter employee number" autocomplete="username" required autofocus></label><label class="field">Password<input type="password" name="password" placeholder="Enter password" autocomplete="current-password" required></label><button class="login-submit">Log In</button></form><div class="signup-area"><p>New personnel requiring access?</p><button type="button" onclick="openSignup()">Sign Up for Approval</button></div></section></main>
<div class="modal" id="signupModal"><div class="modal-box"><h2>Personnel Enrollment</h2><p>Your request will be sent to the Administrator for approval.</p><form method="post" enctype="multipart/form-data" class="grid"><input type="hidden" name="action" value="signup"><label class="field full">Name<input name="name" required></label><label class="field">Employee No.<input name="employee_no" required></label><label class="field">Email Address<input type="email" name="email" required></label><label class="field full"><span><input type="checkbox" name="email_notifications" value="1" checked> Receive PM due email notifications</span></label><label class="field">Designation<select name="designation" required><option value="">Select designation</option><?php foreach (USER_DESIGNATIONS as $option): ?><option value="<?=e($option)?>"><?=e($option)?></option><?php endforeach; ?></select></label><?php renderUserStationChoices(); ?><label class="field full">Personnel Photo (JPG, PNG or WebP; maximum 2 MB)<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required></label><label class="field">Password<input type="password" name="password" minlength="8" autocomplete="new-password" required></label><label class="field">Confirm Password<input type="password" name="confirm_password" minlength="8" autocomplete="new-password" required></label><button type="button" class="btn secondary" onclick="closeModal('signupModal')">Cancel</button><button>Submit for Approval</button></form></div></div>
<script>function openSignup(){const modal=document.getElementById('signupModal');modal.querySelectorAll('input[name="email"],input[name="photo"]').forEach(input=>input.required=false);modal.classList.add('show')}function closeModal(id){document.getElementById(id).classList.remove('show')}document.querySelectorAll('.modal').forEach(m=>m.addEventListener('click',e=>{if(e.target===m)m.classList.remove('show')}));</script>
</body></html><?php exit; endif;?>
<aside class="app-sidebar">
<?php if($currentUser):?><div class="sidebar-user"><?php if(!empty($currentUser['photo'])):?><img class="avatar" src="<?=e($currentUser['photo'])?>" alt="User photo"><?php endif;?><div class="account-info"><b><?=e($currentUser['name'])?></b><small><?=e($currentUser['employee_no'].' · '.$currentUser['designation'])?></small></div></div><?php endif;?>
<nav class="sidebar-links"><a class="<?=$view==='dashboard'?'active':''?>" href="?view=dashboard&year=<?=$calendarYear?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 17a8 8 0 1 1 16 0M12 15l4-4M5 17h14"></path></svg>Dashboard</a><a class="<?=$view==='manage'?'active':''?>" href="?view=manage&year=<?=$calendarYear?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 6h16v14H4zM4 10h16M8 4v4m8-4v4M8 14h2m4 0h2"></path></svg><?=$canManageMachines?'Manage Schedule':'PM Schedule'?></a><a class="<?=$view==='records'?'active':''?>" href="?view=records&year=<?=$calendarYear?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 3h9l4 4v14H6zM14 3v5h5M9 12h7m-7 4h7"></path></svg>PM Records</a><a class="<?=$view==='completed'?'active':''?>" href="?view=completed&year=<?=$calendarYear?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 4h14v16H5zM8 12l3 3 5-6"></path></svg>Completed PM Records</a><a class="<?=$view==='profile'?'active':''?>" href="?view=profile"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM4 21v-2a8 5 0 0 1 16 0v2"></path></svg>My Profile</a><?php if($isAdministrator):?><a class="<?=$view==='admin'?'active':''?>" href="?view=admin"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 3l7 3v5c0 5-3 8-7 10-4-2-7-5-7-10V6zM9 12l2 2 4-4"></path></svg>Admin Approval</a><?php endif;?><?php if($canViewMaintenanceLibrary):?><a class="<?=$view==='aux'?'active':''?>" href="?view=aux"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 6h16v12H4zM8 10h3m2 0h3m-8 4h8"></path></svg>Equipment / Aux Information</a><a class="<?=$view==='checklists'?'active':''?>" href="?view=checklists"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M17 12v8H4V5h11M8 11l3 3 8-9"></path></svg>PM Checklists</a><?php if($canManageMachines):?><a class="<?=$view==='ng_findings'?'active':''?>" href="?view=ng_findings&amp;year=<?=$calendarYear?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 3l10 17H2zM12 9v5m0 3h.01"></path></svg>PM NG Findings</a><?php endif;?><a class="kpi-menu <?=$view==='kpi'?'active':''?>" href="?view=kpi&year=<?=$calendarYear?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 20h16M7 17v-5m5 5V8m5 9V4"></path></svg>PM KPI</a><?php endif;?><?php if($isAdministrator):?><a href="?download_json=1" title="Download the latest complete application data as JSON"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 3v12m-4-4 4 4 4-4M5 16v4h14v-4"></path></svg>Download JSON Backup</a><?php if($canConfigure):?><a class="<?=$view==='configuration'?'active':''?>" href="?view=configuration"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 7h16M4 12h16M4 17h16M8 5v4m8 1v4m-6 1v4"></path></svg>System Configuration</a><?php endif;?><?php endif;?><a class="<?=$view==='procedure'?'active':''?>" href="?view=procedure&year=<?=$calendarYear?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 6c-3-2-6-2-9-1v14c3-1 6-1 9 1 3-2 6-2 9-1V5c-3-1-6-1-9 1Zm0 0v14"></path></svg>Procedure</a><a class="<?=$view==='user_manual'?'active':''?>" <?=$view==='user_manual'?'aria-current="page"':''?> href="?view=user_manual&amp;year=<?=$calendarYear?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 4h13a2 2 0 0 1 2 2v14H7a2 2 0 0 1-2-2V4Zm0 13h15M9 8h7m-7 4h7"></path></svg>User Manual</a><a class="<?=$view==='about'?'active':''?>" <?=$view==='about'?'aria-current="page"':''?> href="?view=about&amp;year=<?=$calendarYear?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20ZM12 11v6m0-10h.01"></path></svg>About</a></nav>
<div class="sidebar-logout"><?php if($currentUser):?><form method="post"><input type="hidden" name="action" value="logout"><button class="btn">Log Out</button></form><?php endif;?></div>
</aside><div class="app-main"><div class="app-heading"><h1>Preventive Maintenance Electronic System</h1><p>Front of Line Equipment · PM-CAL-001 · <?=e((string)$calendarYear)?></p></div>
<main class="wrap">
<?php if($flash):?><div class="flash"><?=e($flash)?></div><?php endif;?>
<?php if ($isEngineer && !$engineerStations): ?>
<div class="flash">Ask an administrator to assign your station before you can access machine records.</div>
<?php endif;?>
<?php if ($view === 'dashboard' && $dashboardCallbackItems): ?>
<section class="panel" style="border:2px solid var(--red);margin-bottom:18px">
 <div class="toolbar"><div><h2 style="margin:0 0 4px;color:var(--red)">Priority Callback Tasks</h2><span>Callback and returned PM items requiring correction must be completed before routine PM work.</span></div><span class="badge status-warning"><?=count($dashboardCallbackItems)?> Open Callback<?=count($dashboardCallbackItems)===1?'':'s'?></span></div>
 <div class="table-wrap"><table class="due-table"><thead><tr><th>No.</th><th>Machine</th><th>Equipment ID</th><th>PM Week</th><th>Callback Details</th><th>Status</th><th>Action</th></tr></thead><tbody>
 <?php foreach ($dashboardCallbackItems as $callbackIndex => $callbackItem): ?>
 <tr class="pm-warning-row"><td><?=$callbackIndex+1?></td><td><b><?=e($callbackItem['name'])?></b></td><td><?=e($callbackItem['code'])?></td><td><?=e((string)$callbackItem['year'])?> · WW<?=str_pad((string)$callbackItem['week'],2,'0',STR_PAD_LEFT)?></td><td><?=e($callbackItem['remarks'])?><?php if ($callbackItem['qa_comment'] !== ''): ?><br><small>QA: <?=e($callbackItem['qa_comment'])?></small><?php endif; ?></td><td><span class="badge status-warning"><?=!empty($callbackItem['is_returned_pm'])?'Return for Correction':'Callback'?></span><br><small><?=($callbackItem['qa_status']==='returned')?'Action Required':'Pending QA Re-Approval'?></small></td><td>
 <?php if ($callbackItem['qa_status']==='returned'): ?>
  <?php if ($canSubmitPm): ?><button type="button" onclick='openCompletion(<?= (int)$callbackItem['equipment_id'] ?>,<?= (int)$callbackItem['week'] ?>,<?= json_encode($callbackItem['frequency'],JSON_HEX_APOS|JSON_HEX_QUOT) ?>,<?= json_encode($callbackItem['name'],JSON_HEX_APOS|JSON_HEX_QUOT) ?>,<?= json_encode($callbackItem['code'],JSON_HEX_APOS|JSON_HEX_QUOT) ?>,<?= json_encode($callbackItem['key'],JSON_HEX_APOS|JSON_HEX_QUOT) ?>)'>Mark Complete</button><?php else: ?><button class="btn secondary" disabled>Maintenance completion required</button><?php endif; ?>
 <?php else: ?><button class="btn secondary" disabled>Pending QA Re-Approval</button><?php endif; ?>
 </td></tr>
 <?php endforeach; ?>
 </tbody></table></div>
</section>
<?php endif; ?>
<?php if ($view === 'dashboard' && $isQa): ?>
<section class="panel">
 <h2>PMs and Callbacks Pending QA Approval</h2>
 <?php $pendingReviews = array_filter($data['qa_reviews'] ?? [], fn($review) => ($review['status'] ?? '') === 'pending' && (($review['type'] ?? '') !== 'callback' || !empty($review['maintenance_completed']))); ?>
 <?php if (!$pendingReviews): ?><p>No items awaiting QA approval.</p><?php endif; ?>
 <?php foreach ($pendingReviews as $key => $review): $log = $review['log']; $isCallback = ($review['type'] ?? '') === 'callback'; ?>
 <details id="qa-<?=e($review['submission_id'])?>" style="margin-bottom:12px">
  <summary><b><?=e($log['equipment_code'])?></b> · <?=e((string)$log['year'])?> WW<?=e((string)$log['week'])?> · <?=e(frequencyName($log['frequency']))?> · <?=$isCallback ? 'Callback' : 'Due '.e($review['due_date'])?></summary>
  <p>Submitted by <?=e($log['technician'])?> on <?=e(date('d/m/Y H:i', strtotime($log['created_at'])))?> IST.<?php if (!$isCallback): ?> PM work date <?=e($log['completed_on'])?>.<?php endif; ?></p>
  <?php if ($log['remarks'] !== ''): ?><p>Maintenance remarks · <?=e($log['remarks'])?></p><?php endif; ?>
  <?php if ($log['checklist']): ?>
  <div class="table-wrap"><table class="due-table"><thead><tr><th>Check Item</th><th>Result</th><th>Remarks</th></tr></thead><tbody>
  <?php foreach ($log['checklist'] as $check): ?><tr><td><?=e($check['item'])?></td><td><?=e($check['result'])?></td><td><?=e($check['remarks'])?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <?php else: ?><p>No equipment checklist was configured for this submission.</p><?php endif; ?>
  <?php if ((int)$log['user_id'] !== (int)$currentUser['id']): ?>
  <form method="post" class="grid" style="margin-top:12px">
   <input type="hidden" name="action" value="review_pm">
   <input type="hidden" name="pm_form_token" value="<?=e($pmFormToken)?>">
   <input type="hidden" name="return_ww" value="<?=$selectedWeek?>">
   <input type="hidden" name="pm_key" value="<?=e($key)?>">
   <input type="hidden" name="submission_id" value="<?=e($review['submission_id'])?>">
   <label class="field full">QA Remarks (required when returning)<textarea name="qa_comment" rows="2"></textarea></label>
   <button name="decision" value="approve"><?=$isCallback ? 'Approve Callback' : 'Approve PM'?></button>
   <button name="decision" value="return" class="btn secondary">Return for Correction</button>
  </form>
  <?php else: ?><p>A different QA user must review this PM.</p><?php endif; ?>
 </details>
 <?php endforeach; ?>
</section>
<?php endif; ?>
<?php if($view==='dashboard' && $isAdministrator):?>
<section class="cards">
 <div class="card"><span>Selected Work Week</span><b>WW<?=str_pad((string)$selectedWeek,2,'0',STR_PAD_LEFT)?></b></div>
 <div class="card"><span>Open PM Dues</span><b style="color:var(--red)"><?=$dueThisWeek?></b></div>
 <div class="card"><span>Completed PM</span><b style="color:var(--green)"><?=$completedThisWeek?></b></div>
 <div class="card"><span>Overdue</span><b style="color:var(--red)"><?=$selectedOverdue?></b></div>
</section>
<?php endif;?>
<?php if($view==='completed'):?>
<section class="panel">
 <div class="toolbar"><div><h2 style="margin:0 0 4px">Completed PM Records — <?=e((string)$calendarYear)?></h2><span>Finalized PM completion records for this year. Select Print / Download PDF to save an individual completed log sheet.</span></div><span class="badge status-done" id="completedPmCount"><?=count($completedPmItems)?> Completed PM<?=count($completedPmItems)===1?'':'s'?></span></div>
 <div class="toolbar" style="justify-content:flex-end;gap:8px;margin:10px 0"><select id="completedWeekFilter" aria-label="Filter completed PMs by work week"><option value="">All Work Weeks</option><?php for($completedWeek=1;$completedWeek<=$weekCount;$completedWeek++):$completedWeekStart=(new DateTimeImmutable())->setISODate($calendarYear,$completedWeek);?><option value="<?=$completedWeek?>">WW<?=str_pad((string)$completedWeek,2,'0',STR_PAD_LEFT)?> · <?=e($completedWeekStart->format('M d'))?>–<?=e($completedWeekStart->modify('+6 days')->format('M d'))?></option><?php endfor;?></select><input id="completedPmSearch" class="search" placeholder="Search equipment name..." aria-label="Search completed PM equipment"><select id="completedEquipmentFilter" aria-label="Filter completed PMs by Equipment ID"><option value="">All Equipment IDs</option><?php foreach($data['equipment'] as $filterEq):?><option value="<?=e(strtolower($filterEq['code']))?>"><?=e($filterEq['code'])?></option><?php endforeach;?></select></div>
 <div class="table-wrap" style="max-height:460px"><table class="due-table" id="completedPmTable"><thead><tr><th>No.</th><th>Machine</th><th>Equipment ID</th><th>PM Week</th><th>Completed Date</th><th>Completed By</th><th>Action</th></tr></thead><tbody>
 <?php if(!$completedPmItems):?><tr><td colspan="7" style="text-align:center;padding:24px">No completed PM records for <?=e((string)$calendarYear)?>.</td></tr><?php endif;?>
 <?php foreach($completedPmItems as $completedIndex=>$completedItem):$completedLog=$completedItem['log'];$completedSheetId='completedPmSheet'.$completedIndex;$completedChecklist=is_array($completedLog['checklist']??null)?$completedLog['checklist']:[];$completedRowWeek=(int)($completedLog['week']??0);?>
 <tr data-week="<?=$completedRowWeek?>" data-code="<?=e(strtolower($completedItem['code']))?>" data-search="<?=e(strtolower($completedItem['name'].' '.$completedItem['code'].' '.($completedLog['technician']??'').' '.$completedRowWeek))?>"><td><?=$completedIndex+1?></td><td><b><?=e($completedItem['name'])?></b></td><td><?=e($completedItem['code'])?></td><td><?=e((string)$completedLog['year'])?> · WW<?=str_pad((string)($completedLog['week']??0),2,'0',STR_PAD_LEFT)?></td><td><?=e(!empty($completedLog['completed_on'])?(new DateTimeImmutable($completedLog['completed_on']))->format('d/m/Y'):'—')?></td><td><?=e((string)($completedLog['technician']??'—'))?></td><td><button type="button" class="btn secondary" onclick="printRecord('<?=e($completedSheetId)?>')">Print / Download PDF</button></td></tr>
 <?php endforeach;?>
 </tbody></table></div>
 <?php foreach($completedPmItems as $completedIndex=>$completedItem):$completedLog=$completedItem['log'];$completedSheetId='completedPmSheet'.$completedIndex;$completedChecklist=is_array($completedLog['checklist']??null)?$completedLog['checklist']:[];$completedQa=$completedLog['qa_approval']??null;?>
 <article class="record-sheet completed-pm-print-source" id="<?=e($completedSheetId)?>" style="display:none">
  <h3><?=e($completedItem['code'])?> — PM Completion Log Sheet</h3><p><?=e($completedItem['name'])?> · <?=e((string)($completedLog['year']??''))?> WW<?=str_pad((string)($completedLog['week']??0),2,'0',STR_PAD_LEFT)?> · <?=e(frequencyName((string)($completedLog['frequency']??'')))?></p>
  <div class="record-meta"><div><b>Machine</b><br><?=e($completedItem['name'])?></div><div><b>Equipment ID</b><br><?=e($completedItem['code'])?></div><div><b>PM Work Date</b><br><?=e(!empty($completedLog['completed_on'])?(new DateTimeImmutable($completedLog['completed_on']))->format('d/m/Y'):'—')?></div><div><b>Frequency</b><br><?=e(frequencyCode((string)($completedLog['frequency']??'')).' – '.frequencyName((string)($completedLog['frequency']??'')))?></div><div><b>Completed By</b><br><?=e((string)($completedLog['technician']??'—'))?></div><div><b>Recorded (IST)</b><br><?=e(!empty($completedLog['created_at'])?date('d/m/Y H:i:s',strtotime($completedLog['created_at'])):'—')?></div><div><b>Reference Document #</b><br><?=e((string)($completedLog['work_order']??'FF ASM 10'))?></div><div><b>Overall Remarks</b><br><?=e((string)($completedLog['remarks']??'—'))?></div></div>
  <div class="record-meta"><div><b>Scheduled Due Date</b><br><?=e($completedItem['scheduled_due_date'] !== '' ? date('d/m/Y', strtotime($completedItem['scheduled_due_date'])) : '—')?></div></div>
  <?php if(is_array($completedQa)):?><div class="record-meta"><div><b>QA Approved By</b><br><?=e((string)($completedQa['reviewer']??'—'))?></div><div><b>QA Approval Date (IST)</b><br><?=e(!empty($completedQa['reviewed_at'])?date('d/m/Y H:i:s',strtotime($completedQa['reviewed_at'])):'—')?></div><div><b>QA Remarks</b><br><?=e((string)($completedQa['comment']??'—'))?></div></div><?php endif;?>
  <?php if($completedChecklist):?><h4>Completed Checklist</h4><table class="record-checklist"><thead><tr><th>No.</th><th>Check Item</th><th>Result</th><th>Remarks</th></tr></thead><tbody><?php foreach($completedChecklist as $completedCheck):?><tr><td><?=e((string)($completedCheck['no']??''))?></td><td><?=e((string)($completedCheck['item']??''))?></td><td><?=e((string)($completedCheck['result']??''))?></td><td><?=e((string)($completedCheck['remarks']??''))?></td></tr><?php endforeach;?></tbody></table><?php else: renderMissingPmChecklist($data, $latestChecklists, $completedLog, $completedItem['code']); endif;?>
  <?php $completedHistory=is_array($completedLog['callback_history']??null)?$completedLog['callback_history']:[];if($completedHistory):?><h4>Callback History</h4><table><thead><tr><th>Callback</th><th>Date and Time</th><th>Updated By</th><th>Remarks</th></tr></thead><tbody><?php foreach($completedHistory as $completedCallback):?><tr><td>#<?=e((string)($completedCallback['callback_no']??''))?></td><td><?=e(!empty($completedCallback['updated_at'])?date('d/m/Y H:i:s',strtotime($completedCallback['updated_at'])):'—')?></td><td><?=e((string)($completedCallback['updated_by']??'—'))?></td><td><?=e((string)($completedCallback['action_remarks']??'—'))?></td></tr><?php endforeach;?></tbody></table><?php endif;?>
 </article>
 <?php endforeach;?>
</section>
<?php elseif($view==='dashboard'):?>
<section class="panel">
 <div class="toolbar"><div><h2 style="margin:0 0 4px">PM Due List — WW<?=str_pad((string)$selectedWeek,2,'0',STR_PAD_LEFT)?></h2><span><?=e($selectedWeekStart->format('M d'))?>–<?=e($selectedWeekEnd->format('M d, Y'))?></span></div><form method="get" style="margin-left:auto"><input type="hidden" name="view" value="dashboard"><input type="hidden" name="year" value="<?=$calendarYear?>"><select name="ww" onchange="this.form.submit()" aria-label="Select Work Week"><?php for($ww=1;$ww<=$weekCount;$ww++):$wwStart=(new DateTimeImmutable())->setISODate($calendarYear,$ww);?><option value="<?=$ww?>" <?=$ww===$selectedWeek?'selected':''?>>WW<?=str_pad((string)$ww,2,'0',STR_PAD_LEFT)?> · <?=e($wwStart->format('M d'))?>–<?=e($wwStart->modify('+6 days')->format('M d'))?></option><?php endfor;?></select></form><input id="dueSearch" class="search" placeholder="Search equipment name..."><select id="equipmentFilter" aria-label="Filter by Equipment ID"><option value="">All Equipment IDs</option><?php foreach($data['equipment'] as $filterEq):?><option value="<?=e(strtolower($filterEq['code']))?>"><?=e($filterEq['code'])?></option><?php endforeach;?></select><button type="button" id="soundAlarmButton" class="btn secondary" onclick="toggleOverdueAlarm()">Due Alarm ON</button></div>
 <div class="table-wrap" style="max-height:none"><table class="due-table" id="dueTable"><thead><tr><th>No.</th><th>Machine</th><th>Equipment ID</th><th>PM Due Date</th><th>Frequency Level</th><th>Status</th><th>Action</th></tr></thead><tbody>
 <?php if(!$dueItems):?><tr><td colspan="7" style="text-align:center;padding:28px">No PM is scheduled for this week.</td></tr><?php endif;?>
 <?php foreach($dueItems as $i=>$item):$isCallbackTask=!empty($item['is_callback']);$daysRemaining=(int)(new DateTimeImmutable(date('Y-m-d')))->diff(new DateTimeImmutable($item['due_date']))->format('%r%a');$alarmClass=$isCallbackTask?'pm-warning-row':($daysRemaining<=0?'pm-warning-row':($daysRemaining<=2?'pm-upcoming-row':''));$statusText=$isCallbackTask?'Callback':($daysRemaining<0?'Overdue':($daysRemaining===0?'Due Today':($daysRemaining<=2?'Due in '.$daysRemaining.' Day'.($daysRemaining===1?'':'s'):'Scheduled')));$statusClass=$isCallbackTask?'status-warning':($daysRemaining<0?'status-overdue':($daysRemaining<=2?'status-warning':'status-due'));
 if (!empty($item['overdue_override'])) {
    $alarmClass = '';
    $statusText = 'Overdue exempt';
    $statusClass = 'status-due';
 }
 ?>
 <tr class="<?=$alarmClass?>" data-due-alarm="<?=empty($item['overdue_override'])&&$daysRemaining<=0?'1':'0'?>" data-code="<?=e(strtolower($item['code']))?>" data-search="<?=e(strtolower($item['name'].' '.$item['code'].' '.frequencyName($item['frequency']).' '.$item['due_date'].' '.($isCallbackTask?'callback':'')))?>"><td><?=$i+1?></td><td><b><?=e($item['name'])?></b></td><td><?=e($item['code'])?></td><td><b><?=$isCallbackTask?'Callback received '.e((new DateTimeImmutable($item['due_date']))->format('d/m/Y')):e((new DateTimeImmutable($item['due_date']))->format('d/m/Y'))?></b></td><td><span class="badge f-<?=e(frequencyCode($item['frequency']))?>"><?=e(frequencyCode($item['frequency']))?> – <?=e(frequencyName($item['frequency']))?></span></td><td><span class="badge <?=$statusClass?> <?=($daysRemaining>0&&$daysRemaining<=2)?'status-alarm':''?>"><?=e($statusText)?></span><?php if($isCallbackTask && !empty($item['callback_remarks'])):?><br><small><?=e($item['callback_remarks'])?></small><?php endif;?>
 <?php if(($item['qa_review']['status']??'')==='pending'):?><br><b>Pending QA Re-Approval</b>
 <?php elseif(($item['qa_review']['status']??'')==='returned'):?><br><b>Callback — Action Required</b><br><?=e($item['qa_review']['review']['comment']??'Complete the callback work and resubmit to QA.')?><?php endif;?>
 </td><td><?php if($isCallbackTask && ($item['qa_review']['status']??'')==='returned'):?>
  <?php if($canSubmitPm):?><button type="button" onclick='openCompletion(<?=$item['equipment_id']?>,<?=$item['week']?>,<?=json_encode($item['frequency'],JSON_HEX_APOS|JSON_HEX_QUOT)?>,<?=json_encode($item['name'],JSON_HEX_APOS|JSON_HEX_QUOT)?>,<?=json_encode($item['code'],JSON_HEX_APOS|JSON_HEX_QUOT)?>,<?=json_encode($item['callback_key'],JSON_HEX_APOS|JSON_HEX_QUOT)?>)'>Mark Complete</button><?php else:?><button class="btn secondary" disabled>Awaiting Maintenance</button><?php endif;?>
 <?php elseif(($item['qa_review']['status']??'')==='pending'):?>
  <?php if($isQa && (int)$item['qa_review']['log']['user_id'] !== (int)$currentUser['id']):?>
  <a class="btn" href="#qa-<?=e($item['qa_review']['submission_id'])?>" onclick="document.getElementById(this.hash.slice(1)).open=true">QA Approval</a>
  <?php else:?><button type="button" disabled>QA Approval</button><?php endif;?>
 <?php elseif($isQa):?>Awaiting Maintenance
 <?php elseif($canSubmitPm):?><button onclick='openCompletion(<?=$item['id']?>,<?=$item['week']?>,<?=json_encode($item['frequency'],JSON_HEX_APOS|JSON_HEX_QUOT)?>,<?=json_encode($item['name'],JSON_HEX_APOS|JSON_HEX_QUOT)?>,<?=json_encode($item['code'],JSON_HEX_APOS|JSON_HEX_QUOT)?>)'>Mark Complete</button><?php else:?><button class="btn secondary" onclick="openLogin()">Log In to Complete</button><?php endif;?></td></tr>
 <?php endforeach;?></tbody></table></div>
</section>
<?php elseif($view==='manage'):?>
<section class="panel">
 <div class="toolbar">
  <form method="get">
   <input type="hidden" name="view" value="manage">
   <label for="calendarYear"><b>Schedule Year</b></label>
   <select id="calendarYear" name="year" onchange="this.form.submit()">
   <?php foreach(PM_CALENDAR_YEARS as $yearOption):?><option value="<?=$yearOption?>" <?=$yearOption===$calendarYear?'selected':''?>><?=$yearOption?></option><?php endforeach;?>
   </select>
   <label for="calendarMonth"><b>Month</b></label>
   <select id="calendarMonth" name="month" onchange="this.form.submit()">
   <option value="" <?=$scheduleMonth===0?'selected':''?>>All months</option>
   <?php for($m=1;$m<=12;$m++):?><option value="<?=$m?>" <?=$m===$scheduleMonth?'selected':''?>><?=e(date('F',mktime(0,0,0,$m,1)))?></option><?php endfor;?>
   </select>
   <noscript><button>View Schedule</button></noscript>
  </form>
  <input id="search" class="search" placeholder="Search equipment name...">
  <select id="equipmentFilter" aria-label="Filter by Equipment ID"><option value="">All Equipment IDs</option><?php foreach($data['equipment'] as $filterEq):?><option value="<?=e(strtolower($filterEq['code']))?>"><?=e($filterEq['code'])?></option><?php endforeach;?></select>
  <?php if($isAdministrator):?>
  <button onclick="openEquipment()">+ Add Equipment</button>
  <?php endif;?>
  <button class="btn secondary" onclick="printSchedule()">Print / Save PDF</button>
  <button class="btn secondary" onclick="exportScheduleExcel()">Export Excel</button>
  <button class="btn secondary" onclick="exportCsv()">Export CSV</button>
  <?php if($isAdministrator):?>
  <form method="post" onsubmit="return confirm('Restore the original reference schedule? Completion logs and changes will be removed.')" style="margin-left:auto"><input type="hidden" name="action" value="reset_data"><button class="btn danger">Reset</button></form>
  <?php elseif(!$canManageMachines):?><span class="badge f-M" style="margin-left:auto">Read-only schedule</span><?php endif;?>
 </div>
 <div class="legend"><span><i class="dot f-W"></i>W – Weekly</span><span><i class="dot f-M"></i>M – Monthly</span><span><i class="dot f-Q"></i>Q – Quarterly</span><span><i class="dot f-H"></i>H – Semi-annual</span><span><i class="dot f-A"></i>A – Annual</span><span>Green outline – Completed</span><span>Red underline – Overdue</span></div>
 <?php if ($scheduleMonth): ?>
 <h2><?=e($monthTitle)?> PM Schedule</h2>
 <p><b><?=array_sum($dailyPmCount)?></b> scheduled PMs · <b><?=max($dailyPmCount)?></b> machines on the busiest day. Daily counts cover all machines.</p>
 <div class="table-wrap"><table id="scheduleTable" class="schedule-calendar monthly-schedule" data-filename="PM_Schedule_<?=e($firstDay->format('Y-m'))?>.csv">
  <colgroup><col class="month-no-column"><col class="month-name-column"><col class="month-code-column"><col class="schedule-frequency-column"></colgroup>
  <?php foreach ($monthWeekSpans as $week): ?><colgroup><col class="month-day-column" span="<?=$week['days']?>"></colgroup><?php endforeach; ?>
  <thead>
   <tr><th class="sticky calendar-fixed" scope="col" rowspan="2">No.</th><th class="sticky2 calendar-fixed" scope="col" rowspan="2">Equipment Name</th><th class="sticky3 calendar-fixed" scope="col" rowspan="2">Equipment ID</th><th class="schedule-frequency calendar-fixed" scope="col" rowspan="2">Frequency</th>
    <?php foreach ($monthWeekSpans as $week): ?>
    <th class="month-week" scope="colgroup" colspan="<?=$week['days']?>" title="<?=e($week['year'].' WW'.$week['week'])?>">WW<?=e($week['week'])?></th>
    <?php endforeach; ?>
   </tr>
   <tr>
    <?php foreach ($monthDays as $date => $day): ?>
    <th class="month-day <?=$day->format('N')==='7'?'sunday':''?> <?=$date===date('Y-m-d')?'today':''?>" scope="col" data-week-label="<?=e($day->format('o').' WW'.$day->format('W'))?>" data-export-label="<?=e($date)?>" title="<?=e($day->format('l, d F Y'))?>"><?=e($day->format('d'))?><small><?=e($day->format('D'))?></small></th>
    <?php endforeach; ?>
   </tr>
   <tr class="daily-count"><th class="sticky" colspan="4" scope="row">Machines scheduled</th>
    <?php foreach ($dailyPmCount as $date => $count): ?>
    <td class="<?=$count>3?'busy-day':''?>"><?=e((string)$count)?></td>
    <?php endforeach; ?>
   </tr>
  </thead>
  <tbody>
   <?php foreach ($calendarMachines as $index => $eq): ?>
   <tr data-code="<?=e(strtolower($eq['code']))?>" data-search="<?=e(strtolower($eq['name'].' '.$eq['code']))?>">
    <td class="sticky"><?=$index+1?></td><td class="sticky2"><?=e($eq['name'])?></td><td class="sticky3"><?=e($eq['code'])?></td><td class="schedule-frequency"><?=e(implode('/',array_intersect(['W','M','Q','H','A'],$eq['schedule'])) ?: '—')?></td>
    <?php foreach ($monthDays as $date => $day):
        $pm = $monthOccurrences[$eq['id']][$date] ?? null;
        $frequency = $pm['frequency'] ?? '';
        $done = $pm && isset($monthCompleted[$pm['year']][$eq['id'].'-'.$pm['week']]);
        $overdueFlag = $pm && !$done && $date < date('Y-m-d')
            && !hasPmOverdueOverride($pm['year'], $pm['week'], $date, date('Y-m-d'));
    ?>
    <td class="<?=$day->format('N')==='7'?'sunday':''?>" data-export-value="<?=e($frequency)?>">
    <?php if ($pm): ?><span class="freq f-<?=e($frequency)?> <?=$done?'done':''?> <?=$overdueFlag?'overdue':''?>" title="<?=e(frequencyName($frequency).' · '.$day->format('d M Y'))?>"><?=e($frequency)?></span><?php endif; ?>
    </td>
    <?php endforeach; ?>
   </tr>
   <?php endforeach; ?>
  </tbody>
 </table></div>
 <?php else: ?>
 <div class="table-wrap"><table id="scheduleTable" class="schedule-calendar annual-schedule" data-filename="PM_Schedule_<?=$calendarYear?>.csv">
  <colgroup><col class="annual-number"><col class="annual-name"><col class="annual-id"><col class="schedule-frequency-column"></colgroup>
  <?php foreach($calendarQuarters as $quarter): ?><colgroup><col class="annual-week" span="<?=$quarter['span']?>"></colgroup><?php endforeach; ?>
  <?php if($canManageMachines): ?><colgroup><col class="annual-actions"></colgroup><?php endif; ?>
  <thead>
  <tr><th class="sticky calendar-fixed" rowspan="3">No.</th><th class="sticky2 calendar-fixed" rowspan="3">Equipment Name</th><th class="sticky3 calendar-fixed" rowspan="3">Equipment ID</th><th class="schedule-frequency calendar-fixed" rowspan="3">Frequency</th><?php foreach($calendarQuarters as $quarter):?><th class="calendar-quarter" colspan="<?=$quarter['span']?>"><?=e($quarter['label'])?></th><?php endforeach;?><?php if($canManageMachines):?><th class="calendar-fixed annual-actions" rowspan="3">Actions</th><?php endif;?></tr>
  <tr><?php foreach($calendarMonths as $month):?><th class="calendar-month" colspan="<?=$month['span']?>"><?=e($month['label'])?></th><?php endforeach;?></tr>
  <tr><?php foreach($calendarWeeks as $calendar):$w=$calendar['week'];$workWeekEnd=$calendar['start']->modify('+6 days');?><th data-export-label="WW<?=str_pad((string)$w,2,'0',STR_PAD_LEFT)?>" class="calendar-week <?=$w===$currentWeek?'today':''?>" title="WW<?=str_pad((string)$w,2,'0',STR_PAD_LEFT)?> coverage <?=e($calendar['start']->format('d M Y'))?> to <?=e($workWeekEnd->format('d M Y'))?>"><?=e(substr((string)$calendarYear,-2).str_pad((string)$w,2,'0',STR_PAD_LEFT))?><small><?=e($calendar['start']->format('d'))?>–<?=e($workWeekEnd->format('d'))?></small></th><?php endforeach;?></tr>
 </thead><tbody>
 <?php foreach($calendarMachines as $index=>$eq):?>
  <tr data-code="<?=e(strtolower($eq['code']))?>" data-search="<?=e(strtolower($eq['name'].' '.$eq['code']))?>"><td class="sticky"><?=$index+1?></td><td class="sticky2"><?=e($eq['name'])?></td><td class="sticky3"><?=e($eq['code'])?></td><td class="schedule-frequency"><?=e(implode('/',array_intersect(['W','M','Q','H','A'],$eq['schedule'])) ?: '—')?></td>
  <?php foreach($eq['schedule'] as $i=>$freq):$week=$i+1;$key=$eq['id'].'-'.$week;$isDone=isset($completed[$key]);$isOverdue=$freq!==''&&!$isDone&&!empty($eq['due_dates'][$i])&&$eq['due_dates'][$i]<date('Y-m-d')&&!hasPmOverdueOverride($calendarYear,$week,$eq['due_dates'][$i],date('Y-m-d'));?>
   <?php $cellDueDate=(string)($eq['due_dates'][$i]??'');if($cellDueDate!=='')$cellDueDate=advanceToPreviousScheduleDay(new DateTimeImmutable($cellDueDate))->format('Y-m-d');$cellDateLabel=$cellDueDate!==''?(new DateTimeImmutable($cellDueDate))->format('d'):'';$cellTitle=frequencyName($freq).($cellDueDate!==''?' · Perform on '.(new DateTimeImmutable($cellDueDate))->format('d/m/Y'):'');$displayFreq=frequencyCode($freq);?><td><?php if($canManageMachines):?><button class="freq f-<?=$displayFreq?:'none'?> <?=$isDone?'done':''?> <?=$isOverdue?'overdue':''?>" data-id="<?=$eq['id']?>" data-week="<?=$week?>" data-freq="<?=e($freq)?>" data-due-date="<?=e($cellDueDate)?>" data-code="<?=e($eq['code'])?>" data-name="<?=e($eq['name'])?>" title="<?=e($cellTitle)?>"><span class="freq-code"><?=e($displayFreq?:'+')?></span><small class="freq-date"><?=e($cellDateLabel)?></small></button><?php else:?><span data-freq="<?=e($freq)?>" class="freq f-<?=$displayFreq?:'none'?> <?=$isDone?'done':''?> <?=$isOverdue?'overdue':''?>" data-due-date="<?=e($cellDueDate)?>" title="<?=e($cellTitle)?>"><span class="freq-code"><?=e($displayFreq?:'–')?></span><small class="freq-date"><?=e($cellDateLabel)?></small></span><?php endif;?></td>
  <?php endforeach;?>
  <?php if($canManageMachines):?><td class="annual-actions"><div class="actions"><button class="small" onclick='openEquipment(<?=json_encode($eq,JSON_HEX_APOS|JSON_HEX_QUOT)?>)'>Edit</button><?php if($isAdministrator):?><form method="post" onsubmit="return confirm('Delete this equipment?')"><input type="hidden" name="action" value="delete_equipment"><input type="hidden" name="id" value="<?=$eq['id']?>"><button class="small btn danger">Delete</button></form><?php endif;?></div></td><?php endif;?></tr>
 <?php endforeach;?></tbody></table></div>
 <?php endif; ?>
</section>
<?php elseif($view==='records'):?>
<section class="panel">
 <h2 style="margin-top:0">Machine PM Records</h2>
 <form method="get" class="toolbar"><input type="hidden" name="view" value="records"><input type="hidden" name="year" value="<?=$calendarYear?>"><label for="recordEquipment"><b>Equipment ID</b></label><select id="recordEquipment" name="equipment_id" required><option value="">Select Equipment ID</option><?php foreach($data['equipment'] as $filterEq):?><option value="<?=$filterEq['id']?>" <?=$recordEquipmentId===(int)$filterEq['id']?'selected':''?>><?=e($filterEq['code'].' — '.$filterEq['name'])?></option><?php endforeach;?></select><label for="recordWorkWeek"><b>Work Week (WW)</b></label><select id="recordWorkWeek" name="record_ww" required><option value="">Select Work Week</option><?php for($recordWeekOption=1;$recordWeekOption<=$weekCount;$recordWeekOption++):$recordWeekStart=(new DateTimeImmutable())->setISODate($calendarYear,$recordWeekOption);$recordWeekEnd=$recordWeekStart->modify('+5 days');?><option value="<?=$recordWeekOption?>" <?=$recordWorkWeek===$recordWeekOption?'selected':''?>>WW<?=str_pad((string)$recordWeekOption,2,'0',STR_PAD_LEFT)?> · <?=e($recordWeekStart->format('M d'))?>–<?=e($recordWeekEnd->format('M d'))?></option><?php endfor;?></select><button>Search PM Records</button><?php if($recordEquipment && $recordWorkWeek>0 && $recordLogs):?><button type="button" class="btn secondary" onclick="printAllRecords()">Export Filtered PDF</button><?php endif;?></form>
 <?php if(!$recordSearchSubmitted):?>
 <p>Select an Equipment ID and Work Week (WW) to display the scheduled PM and any completed log sheet.</p>
 <h3>Past Scheduled PMs Without a Finalized Record</h3>
 <?php if ($historicalMissingRecords): ?>
 <div class="table-wrap" style="max-height:480px">
  <table class="due-table">
   <thead><tr><th>Scheduled Date</th><th>Work Week</th><th>Machine ID</th><th>Machine</th><th>Frequency</th><th>Sheet</th></tr></thead>
   <tbody>
   <?php foreach ($historicalMissingRecords as $row): ?>
    <tr>
     <td><?=e(date('d/m/Y', strtotime($row['due_date'])))?></td>
     <td>WW<?=sprintf('%02d',$row['week'])?></td>
     <td><?=e($row['code'])?></td>
     <td><?=e($row['name'])?></td>
     <td><?=e(frequencyName($row['frequency']))?></td>
     <td><a class="btn secondary" href="?view=records&amp;year=<?=$calendarYear?>&amp;equipment_id=<?=$row['id']?>&amp;record_ww=<?=$row['week']?>">View Reference Sheet</a></td>
    </tr>
   <?php endforeach; ?>
   </tbody>
  </table>
 </div>
 <?php else: ?><p>No scheduled PMs from previous months are missing a finalized record in this calendar.</p><?php endif; ?>
 <?php elseif($recordEquipmentId<=0 || $recordWorkWeek<=0):?><div class="flash">Please select both Equipment ID and Work Week (WW).</div>
 <?php elseif(!$recordEquipment):?><div class="flash">Please select a valid Equipment ID.</div>
 <?php elseif(!$recordLogs && $recordFrequency !== '' && $recordDueDate !== ''):?>
 <article class="record-sheet" id="scheduledPmSheet">
  <h3><?=e($recordEquipment['code'])?> — Scheduled PM Log Sheet</h3>
  <div class="record-meta">
   <div><b>Machine</b><br><?=e($recordEquipment['name'])?></div>
   <div><b>Calendar / Work Week</b><br><?=$calendarYear?> WW<?=sprintf('%02d',$recordWorkWeek)?></div>
   <div><b>Scheduled Frequency</b><br><?=e(frequencyName($recordFrequency))?></div>
   <div><b>Scheduled Due Date</b><br><?=e(date('d/m/Y', strtotime($recordDueDate)))?></div>
  </div>
  <p>No finalized completion has been recorded.<?=hasPmOverdueOverride($calendarYear,$recordWorkWeek,$recordDueDate,date('Y-m-d'))?' This occurrence is exempt from overdue reporting.':''?></p>
  <?php renderMissingPmChecklist($data, $latestChecklists, [
      'equipment_id' => $recordEquipmentId,
      'frequency' => $recordFrequency,
  ], (string)$recordEquipment['code'], false); ?>
 </article>
 <button type="button" class="btn secondary" onclick="printRecord('scheduledPmSheet')">Print / Download PDF</button>
 <?php elseif(!$recordLogs):?><div class="flash">No completed PM record was found for <?=e($recordEquipment['code'])?> in WW<?=str_pad((string)$recordWorkWeek,2,'0',STR_PAD_LEFT)?>.</div>
 <?php else:?><p><b><?=e($recordEquipment['code'])?></b> — <?=e($recordEquipment['name'])?> · WW<?=str_pad((string)$recordWorkWeek,2,'0',STR_PAD_LEFT)?> · <?=count($recordLogs)?> completed record(s)</p>
 <div id="recordResults">
 <?php foreach($recordLogs as $recordNo=>$log):$checklist=is_array($log['checklist']??null)?$log['checklist']:[];$sheetId='recordSheet'.$recordNo; $callbackKey=callbackReviewKey($log); $callbackReview=$data['qa_reviews'][$callbackKey]??null;?>
  <article class="record-sheet" id="<?=e($sheetId)?>" style="border:1px solid #dfd2d3;border-radius:9px;padding:16px;margin:14px 0;background:#fff">
   <div class="toolbar record-actions"><div><h3 style="margin:0 0 5px"><?=e($recordEquipment['code'])?> — PM Completion Log Sheet</h3><span>WW<?=str_pad((string)($log['week']??''),2,'0',STR_PAD_LEFT)?> · <?=e(frequencyName((string)($log['frequency']??'')))?></span></div>
   <?php if (($callbackReview['status'] ?? '') === 'pending'): ?>
   <b style="margin-left:auto">Callback Pending QA Approval</b>
   <?php elseif ($checklist && $canSubmitPm): ?>
   <?php if (($callbackReview['status'] ?? '') === 'returned'): ?><span>Callback returned by QA · <?=e($callbackReview['review']['comment'])?></span><?php endif; ?>
   <button type="button" class="btn" style="margin-left:auto" onclick='openCallback(<?=json_encode(['record_index'=>(int)$log['_record_index'],'callback_key'=>$callbackKey,'callback_version'=>count($log['callback_history']??[]),'requires_qa'=>$qaRules['callback']||$callbackReview!==null,'equipment_id'=>(int)$recordEquipment['id'],'equipment_code'=>$recordEquipment['code'],'equipment_name'=>$recordEquipment['name'],'week'=>(int)($log['week']??0),'frequency'=>(string)($log['frequency']??''),'checklist'=>$checklist,'last_callback_action'=>(string)($log['last_callback_action']??'')],JSON_HEX_APOS|JSON_HEX_QUOT)?>)'>Callback</button><?php endif; ?><button type="button" class="btn secondary" onclick="printRecord('<?=e($sheetId)?>')">Export PDF</button></div>
   <div class="record-meta"><div><b>Machine</b><br><?=e($recordEquipment['name'])?></div><div><b>Equipment ID</b><br><?=e($recordEquipment['code'])?></div><div><b><?=isset($log['qa_approval'])?'PM Work Date':'Completion Date'?></b><br><?=e(!empty($log['completed_on'])?(new DateTimeImmutable($log['completed_on']))->format('d/m/Y'):'—')?></div><div><b>Frequency</b><br><?=e(frequencyCode((string)($log['frequency']??'')).' – '.frequencyName((string)($log['frequency']??'')))?></div><div><b>Completed By</b><br><?=e((string)($log['technician']??'—'))?></div><div><b>Recorded (IST)</b><br><?=e(!empty($log['created_at'])?date('d/m/Y H:i:s',strtotime($log['created_at'])):'—')?></div><div><b>Reference Document #</b><br>FF ASM 10</div><div><b>Overall Remarks</b><br><?=e((string)($log['remarks']??'—'))?></div></div>
   <div class="record-meta"><div><b>Scheduled Due Date</b><br><?=e($recordDueDate !== '' ? date('d/m/Y', strtotime($recordDueDate)) : '—')?></div></div>
   <?php if (isset($log['qa_approval'])): $qa = $log['qa_approval']; ?>
   <div class="record-meta">
    <div><b>Due Date at QA Submission</b><br><?=e(!empty($log['qa_due_date']) ? date('d/m/Y', strtotime($log['qa_due_date'])) : '—')?></div>
    <div><b>QA Approved By</b><br><?=e($qa['reviewer'])?></div>
    <div><b>QA Approval / Final Completion (IST)</b><br><?=e(date('d/m/Y H:i:s', strtotime($qa['reviewed_at'])))?></div>
    <div><b>QA Remarks</b><br><?=e($qa['comment'] ?: '—')?></div>
   </div>
   <?php endif; ?>
   <?php if($checklist):?><h4>Completed Checklist</h4><div class="table-wrap" style="max-height:none"><table class="due-table record-checklist" style="min-width:650px"><thead><tr><th>No.</th><th>Check Item</th><th>Result</th><th>Remarks</th></tr></thead><tbody><?php foreach($checklist as $check):?><tr><td><?=e((string)($check['no']??''))?></td><td><b><?=e((string)($check['item']??''))?></b></td><td><span class="badge <?=($check['result']??'')==='NG'?'status-due':'status-done'?>"><?=e((string)($check['result']??''))?></span></td><td style="white-space:normal;min-width:220px"><?=e((string)($check['remarks']??''))?></td></tr><?php endforeach;?></tbody></table></div>
   <?php else: renderMissingPmChecklist($data, $latestChecklists, $log, $recordEquipment['code']); endif;?>
   <?php $callbackHistory=is_array($log['callback_history']??null)?$log['callback_history']:[];if($callbackHistory):?><h4>Callback History</h4><div class="table-wrap" style="max-height:none"><table class="due-table" style="min-width:700px"><thead><tr><th>Callback</th><th>Date and Time (IST)</th><th>Updated By</th><th>Action Performed / Remarks</th></tr></thead><tbody><?php foreach($callbackHistory as $callback):?><tr><td>#<?=e((string)($callback['callback_no']??''))?></td><td><?=e(!empty($callback['updated_at'])?date('d/m/Y H:i:s',strtotime($callback['updated_at'])):'—')?></td><td><?=e((string)($callback['updated_by']??'—'))?></td><td style="white-space:normal;min-width:300px"><?=e((string)($callback['action_remarks']??'—'))?>
   <?php if (isset($callback['qa_approval'])): $callbackQa=$callback['qa_approval']; ?>
   <br><b>QA approved by</b> <?=e($callbackQa['reviewer'])?> · <?=e(date('d/m/Y H:i:s',strtotime($callbackQa['reviewed_at'])))?> IST
   <?php if ($callbackQa['comment'] !== ''): ?><br><?=e($callbackQa['comment'])?><?php endif; ?>
   <?php endif; ?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
  </article>
 <?php endforeach;?></div><?php endif;?>
</section>
<?php elseif($view==='aux'):?>
<section class="panel">
 <div class="toolbar"><div><h2 style="margin:0 0 4px">Equipment / Aux Information</h2><span>Equipment master list</span></div><?php if($isAdministrator || $engineerStations):?><button type="button" style="margin-left:auto" onclick="openAuxInformation()">+ Add Information</button><?php endif;?></div>
 <div class="toolbar"><label>Machine ID <select id="auxMachineIdFilter"><option value="">All Machine IDs</option><?php foreach($auxMachineIds as $option):?><option value="<?=e(strtolower($option))?>"><?=e($option)?></option><?php endforeach;?></select></label><label>Category <select id="auxCategoryFilter"><option value="">All Categories</option><?php foreach($auxCategories as $option):?><option value="<?=e(strtolower($option))?>"><?=e($option)?></option><?php endforeach;?></select></label><label>Machine Name <select id="auxMachineNameFilter"><option value="">All Machine Names</option><?php foreach($auxMachineNames as $option):?><option value="<?=e(strtolower($option))?>"><?=e($option)?></option><?php endforeach;?></select></label><button type="button" class="btn secondary" onclick="resetAuxFilters()">Reset Filters</button><button type="button" class="btn secondary" onclick="printAuxInformation()">Export PDF</button><button type="button" class="btn secondary" onclick="exportAuxExcel()">Export Excel</button></div>
 <div class="table-wrap" style="max-height:72vh"><table class="due-table" id="auxTable" style="min-width:1700px"><thead><tr><th>No.</th><?php foreach($data['aux_headers'] as $header):?><th><?=e((string)$header)?></th><?php endforeach;?><th <?=$canManageMachines?'':'hidden'?>>Action</th></tr></thead><tbody>
 <?php foreach($data['aux_information'] as $index=>$auxRow):$values=normalizeAuxInformationRow(is_array($auxRow['values']??null)?$auxRow['values']:[]);?><tr data-machine-id="<?=e(strtolower($values[0]))?>" data-machine-name="<?=e(strtolower($values[1]))?>" data-category="<?=e(strtolower($values[4]))?>"><td><?=$index+1?></td><?php foreach($values as $value):?><td><?=e((string)$value)?></td><?php endforeach;?><td <?=$canManageMachines?'':'hidden'?>><?php if($canManageMachines):?><div class="actions"><button type="button" class="small" onclick='openAuxInformation(<?=json_encode(['id'=>(int)$auxRow['id'],'values'=>$values],JSON_HEX_APOS|JSON_HEX_QUOT)?>)'>Edit</button><?php if($isAdministrator):?><form method="post" onsubmit="return confirm('Delete this Equipment / Aux Information record?')"><input type="hidden" name="action" value="delete_aux_information"><input type="hidden" name="id" value="<?=(int)$auxRow['id']?>"><button class="small btn danger">Delete</button></form><?php endif;?></div><?php endif;?></td></tr><?php endforeach;?>
 </tbody></table></div>
</section>
<?php elseif($view==='checklists'):?>
<section class="panel">
 <h2 style="margin-top:0">Blank PM Checklist Library</h2><p>Machine IDs with the same model share a PM checklist.</p>
 <?php $checklistModes = ['view'=>'View Checklist'];
 if ($canManageMachines) $checklistModes['create'] = 'Create Checklist';
 foreach ($checklistModes as $mode => $label):
     $viewing=$mode==='view';
     $selectedCategory=$viewing?(string)($_GET['checklist_category']??''):'';
     $selectedMachine=$viewing?(string)($_GET['checklist_machine']??''):'';
     $modelOptions = !$viewing && $isEngineer
         ? array_filter($auxModelNumbers, fn($model) => !isset($engineerScope['sharedModels'][strtolower($model)]))
         : ($viewing ? $checklistViewModels : $auxModelNumbers);
     natcasesort($modelOptions);
 ?>
 <h3><?=e($label)?></h3>
 <form method="<?=$viewing?'get':'post'?>" class="toolbar checklist-selection">
  <?php if ($viewing): ?><input type="hidden" name="view" value="checklists">
  <?php else: ?><input type="hidden" name="action" value="create_checklist_template"><?php endif; ?>
  <label class="field">Category
   <select name="checklist_category">
    <option value="">All categories</option>
    <?php foreach($auxCategories as $option): ?><option value="<?=e($option)?>" <?=$selectedCategory===$option?'selected':''?>><?=e($option)?></option><?php endforeach; ?>
   </select>
  </label>
  <label class="field">Machine Name
   <select name="checklist_machine">
    <option value="">All machines</option>
    <?php foreach($auxMachineNames as $option): ?><option value="<?=e($option)?>" <?=$selectedMachine===$option?'selected':''?>><?=e($option)?></option><?php endforeach; ?>
   </select>
  </label>
  <?php if ($viewing): ?>
  <label class="field">Machine ID
   <select name="checklist_machine_id">
    <option value="">All Machine IDs</option>
    <?php foreach ($auxMachineIds as $option): ?>
    <option value="<?=e($option)?>" <?=$checklistMachineId===$option?'selected':''?>><?=e($option)?></option>
    <?php endforeach; ?>
   </select>
  </label>
  <?php endif; ?>
  <label class="field">Model Number
   <select name="model_number" required>
    <option value="">Select model</option>
    <?php foreach($modelOptions as $option): ?><option value="<?=e($option)?>" <?=$viewing&&$checklistModelNumber===$option?'selected':''?>><?=e($option)?></option><?php endforeach; ?>
   </select>
  </label>
  <button style="align-self:end"><?=$viewing?'View Checklist':'Create Model Checklist'?></button>
 </form>
 <?php endforeach; ?>
 <script>
  (() => {
   const equipment = <?=json_encode($checklistSelectOptions, JSON_HEX_TAG|JSON_INVALID_UTF8_SUBSTITUTE)?>;
   const compare = (a,b) => a.localeCompare(b,undefined,{numeric:true,sensitivity:'base'});
   for(const form of document.querySelectorAll('.checklist-selection')){
    const {checklist_category:category,checklist_machine:machine,checklist_machine_id:machineId,model_number:model}=form.elements;
    function update(select,choices){
     const selected=select.value;
     const values=[...new Set(choices.filter(Boolean))].sort(compare);
     select.replaceChildren(select.options[0],...values.map(value=>new Option(value,value)));
     select.value=values.includes(selected)?selected:'';
    }
    const allowedModels=new Set(Array.from(model.options,option=>option.value));
    function filter(){
     const categoryMatches=equipment.filter(row=>!category.value||row.category===category.value);
     update(machine,categoryMatches.map(row=>row.machine));
     const machineMatches=categoryMatches.filter(row=>!machine.value||row.machine===machine.value);
     if (machineId) update(machineId,machineMatches.map(row=>row.code));
     const selectedMachines = machineId?.value
         ? machineMatches.filter(row=>row.code===machineId.value) : machineMatches;
     update(model,selectedMachines.map(row=>machineId ? row.view_model : row.model).filter(value=>allowedModels.has(value)));
     if (machineId?.value && model.options.length===2) model.selectedIndex=1;
    }
    category.addEventListener('change',filter);
    machine.addEventListener('change',filter);
    machineId?.addEventListener('change',filter);
    filter();
   }
  })();
 </script>
 <?php $templatesToShow=$selectedChecklistTemplate?[$selectedChecklistTemplate]:[]; if($checklistModelNumber==='' ):?><div class="flash">Select a Model Number to display its PM checklist.</div><?php elseif(!$templatesToShow):?><div class="flash">No checklist has been created for model <?=e($checklistModelNumber)?>.</div><?php endif;?>
 <?php foreach($templatesToShow as $template): $canEditTemplate = $canManageMachines && (!$isEngineer || !isset($engineerScope['sharedModels'][strtolower(trim($template['model_number']))])); ?><article class="record-sheet checklist-template" id="template<?=(int)$template['id']?>" style="border:1px solid #dfd2d3;border-radius:9px;padding:16px;margin:14px 0"><div class="toolbar"><div><h3 style="margin:0">Model: <?=e($template['model_number'])?></h3><small>Shared Blank PM Checklist · <?=count($template['items']??[])?> item(s)</small></div><?php if($canEditTemplate):?><button type="button" style="margin-left:auto" onclick='openChecklistItem(<?=(int)$template['id']?>,<?=json_encode($template['model_number'],JSON_HEX_APOS|JSON_HEX_QUOT)?>)'>+ Add Check Item</button><?php endif;?><button type="button" class="btn secondary" onclick="printBlankChecklist('template<?=(int)$template['id']?>')">Export Blank PDF</button><?php if($isAdministrator):?><form method="post" onsubmit="return confirm('Delete this entire checklist template?')"><input type="hidden" name="action" value="delete_checklist_template"><input type="hidden" name="template_id" value="<?=(int)$template['id']?>"><button class="btn danger">Delete Checklist</button></form><?php endif;?></div><div class="table-wrap" style="max-height:none"><table class="due-table blank-checklist-table"><colgroup><col style="width:5%"><col style="width:67%"><col style="width:13%"><col style="width:15%"></colgroup><thead><tr><th>No.</th><th>Check Item</th><th>Applicable Frequencies</th><th <?=$canManageMachines?'':'hidden'?>>Action</th></tr></thead><tbody><?php foreach(($template['items']??[]) as $itemNo=>$item):?><tr><td><?=$itemNo+1?></td><td><b><?=e($item['check_item'])?></b></td><td><?=e(implode(', ',array_map(fn($level) => $level === 'S' ? 'Per shift' : $level, $item['frequencies']??[])))?></td><td <?=$canManageMachines?'':'hidden'?>><?php if($canEditTemplate):?><div class="actions"><button type="button" class="small" onclick='openChecklistItem(<?=(int)$template['id']?>,<?=json_encode($template['model_number'],JSON_HEX_APOS|JSON_HEX_QUOT)?>,<?=json_encode($item,JSON_HEX_APOS|JSON_HEX_QUOT)?>)'>Edit</button><form method="post" onsubmit="return confirm('Delete this checklist item?')"><input type="hidden" name="action" value="delete_checklist_item"><input type="hidden" name="template_id" value="<?=(int)$template['id']?>"><input type="hidden" name="item_id" value="<?=(int)$item['id']?>"><button class="small btn danger">Delete</button></form></div><?php elseif($canManageMachines):?>Shared model<?php endif;?></td></tr><?php endforeach;?><?php if(empty($template['items'])):?><tr><td colspan="4"><?=$canEditTemplate?'Blank checklist — add the first check item.':'No check items have been added.'?></td></tr><?php endif;?></tbody></table></div></article><?php endforeach;?>
</section>
<?php elseif($view==='kpi'):?>
<section class="panel">
 <h2>PM KPI</h2>
 <?php if ($kpiMetric === 'simulation'): ?>
 <p class="flash"><strong>Simulation only.</strong> The chart assumes all eligible PMs are complete, including those without saved checklists. Each PM due in November 2026 with a callback reduces the simulated rate once. Other periods with eligible PMs show 100%. Use Completion rate to see actual recorded performance.</p>
 <?php endif; ?>
 <form method="get" class="toolbar" aria-label="PM KPI filters">
  <input type="hidden" name="view" value="kpi">
  <label class="field">Metric<select name="kpi_metric"><option value="all">All rates</option>
   <?php foreach ($kpiMetrics as $key => [$name]): ?><option value="<?=e($key)?>" <?=$key===$kpiMetric?'selected':''?>><?=e($name)?></option><?php endforeach; ?>
  </select></label>
  <label class="field">Frequency<select name="kpi_frequency"><option value="">All frequencies</option>
   <?php foreach ($kpiFrequencies as $key => $name): ?><option value="<?=e($key)?>" <?=$key===$kpiFrequency?'selected':''?>><?=e($name)?></option><?php endforeach; ?>
  </select></label>
  <label class="field">Year<select name="year">
   <?php foreach (PM_CALENDAR_YEARS as $year): ?><option value="<?=$year?>" <?=$year===$calendarYear?'selected':''?>><?=$year?></option><?php endforeach; ?>
  </select></label>
  <?php foreach (['kpi_start_ww'=>['Start workweek',$kpiStartWeek], 'kpi_end_ww'=>['End workweek',$kpiEndWeek]] as $key => [$label,$selected]): ?>
  <label class="field"><?=e($label)?><select name="<?=e($key)?>">
   <?php for ($week=1;$week<=53;$week++): ?><option value="<?=$week?>" <?=$week===$selected?'selected':''?>>WW<?=sprintf('%02d',$week)?></option><?php endfor; ?>
  </select></label>
  <?php endforeach; ?>
  <label class="field">Group by<select name="kpi_trend_period">
   <?php foreach ($kpiPeriods as $key => $label): ?><option value="<?=e($key)?>" <?=$key===$kpiTrendPeriod?'selected':''?>><?=e($label)?></option><?php endforeach; ?>
  </select></label>
  <?php foreach ($kpiMetrics as $metric => [$label]): ?>
  <label class="field"><?=e(ucfirst($metric))?> goal (%)
   <input type="number" name="kpi_goal_<?=e($metric)?>" min="0" max="100" step="any" value="<?=e((string)$kpiGoals[$metric])?>" placeholder="Optional" style="width:110px">
  </label>
  <?php endforeach; ?>
  <button type="submit" style="align-self:end">Apply Filters</button>
  <a class="btn secondary" style="align-self:end" href="?view=kpi&amp;year=<?=$calendarYear?>">Reset</a>
 </form>
</section>
<section class="cards" style="margin-top:16px">
 <?php foreach ($kpiShown as $metric => [$label,$color]): ?>
 <div class="card"><span><?=e($label)?></span><b style="color:<?=e($color)?>"><?=e($kpiFormatRate($kpiRate($kpiTotals,$metric)))?></b>
 <small><?=$kpiTotals[$metric]?> of <?=$kpiDenominator($kpiTotals,$metric)?> <?=$metric==='callback'?'completed PMs':($metric==='simulation'?'eligible PMs in simulation':'eligible PMs')?></small></div>
 <?php endforeach; ?>
</section>
<section class="panel" style="margin-top:16px">
 <h3><?=e($kpiPeriods[$kpiTrendPeriod])?> PM Rates · <?=$calendarYear?></h3>
 <p>WW<?=sprintf('%02d',$kpiStartWeek)?>–WW<?=sprintf('%02d',$kpiEndWeek)?>. Rates use the scheduled due period. Eligible PMs are due by today or already completed.</p>
 <?php if (!$kpiBuckets): ?><p>No eligible PMs match these filters.</p><?php else:
   $chartWidth = max(780, count($kpiBuckets)*42+80);
   $chartX = fn(int $i): float => 55+($i+0.5)*(($chartWidth-75)/count($kpiBuckets));
 ?>
 <div class="toolbar" aria-label="Chart legend">
  <?php foreach ($kpiShown as $metric => [$label,$color]): ?>
   <strong style="color:<?=e($color)?>">● <?=e($label)?></strong>
   <?php if ($kpiGoals[$metric] !== null): ?><span style="color:<?=e($color)?>">Dashed goal <?=e((string)$kpiGoals[$metric])?>%</span><?php endif; ?>
  <?php endforeach; ?>
 </div>
 <div class="table-wrap">
  <svg viewBox="0 0 <?=$chartWidth?> 275" role="img" aria-label="Filtered PM percentage trend" style="display:block;width:100%;min-width:<?=$chartWidth?>px">
   <?php foreach ([0,25,50,75,100] as $percent): $y=220-1.95*$percent; ?>
   <line x1="55" y1="<?=$y?>" x2="<?=$chartWidth-20?>" y2="<?=$y?>" stroke="#e5d9da"/>
   <text x="45" y="<?=$y+4?>" text-anchor="end" font-size="12" fill="#5f5151"><?=$percent?>%</text>
   <?php endforeach; ?>
   <?php foreach ($kpiShown as $metric => [$label,$color]): if ($kpiGoals[$metric] === null) continue; $y=220-1.95*$kpiGoals[$metric]; ?>
   <line x1="55" y1="<?=$y?>" x2="<?=$chartWidth-20?>" y2="<?=$y?>" stroke="<?=e($color)?>" stroke-width="1.7" stroke-dasharray="7 5"><title><?=e($label.' goal '.$kpiGoals[$metric].'%')?></title></line>
   <?php endforeach; ?>
   <?php foreach ($kpiShown as $metric => [$label,$color]): $previous=null; $index=0; ?>
   <?php foreach ($kpiBuckets as $bucket => $counts): $x=$chartX($index++); $rate=$kpiRate($counts,$metric);
      if ($rate===null) { $previous=null; continue; }
      $y=220-1.95*$rate; ?>
    <?php if ($previous): ?><line x1="<?=$previous[0]?>" y1="<?=$previous[1]?>" x2="<?=$x?>" y2="<?=$y?>" stroke="<?=e($color)?>" stroke-width="2"/><?php endif; ?>
    <circle cx="<?=$x?>" cy="<?=$y?>" r="5" fill="<?=e($color)?>"><title><?=e($kpiBucketLabel($bucket).' · '.$label.' '.$kpiFormatRate($rate).' ('.$counts[$metric].'/'.$kpiDenominator($counts,$metric).')')?></title></circle>
    <?php $previous=[$x,$y]; ?>
   <?php endforeach; endforeach; ?>
   <?php $index=0; foreach (array_keys($kpiBuckets) as $bucket): ?>
    <text x="<?=$chartX($index++)?>" y="245" text-anchor="middle" font-size="12" fill="#5f5151"><?=e($kpiBucketLabel($bucket))?></text>
   <?php endforeach; ?>
  </svg>
 </div>
 <?php endif; ?>
 <p><small>Callback rate counts completed PMs with at least one callback, divided by completed PMs. Overdue and completion rates divide by eligible PMs. A dash indicates a zero denominator.</small></p>
</section>
<section class="panel" style="margin-top:16px">
 <h3>Rate Details by Period</h3>
 <div class="table-wrap"><table class="due-table" style="min-width:560px">
  <thead><tr><th>Period</th><?php foreach ($kpiShown as [$label]): ?><th><?=e($label)?></th><?php endforeach; ?></tr></thead>
  <tbody><?php foreach ($kpiBuckets as $bucket => $counts): ?><tr><td><?=e($kpiBucketLabel($bucket))?></td>
   <?php foreach ($kpiShown as $metric => $unused): ?><td><?=e($kpiFormatRate($kpiRate($counts,$metric)))?> (<?=$counts[$metric]?> / <?=$kpiDenominator($counts,$metric)?>)</td><?php endforeach; ?></tr>
  <?php endforeach; ?>
  <?php if (!$kpiBuckets): ?><tr><td colspan="<?=count($kpiShown)+1?>">No periods match these filters.</td></tr><?php endif; ?></tbody>
 </table></div>
</section>
<?php if (isset($kpiShown['overdue'])): ?>
<section class="panel" style="margin-top:16px"><h3 style="margin-top:0">Overdue PM Details</h3><div class="table-wrap" style="max-height:420px"><table class="due-table" style="min-width:850px"><thead><tr><th>No.</th><th>Machine</th><th>Equipment ID</th><th>Work Week</th><th>Due Date</th><th>Frequency</th></tr></thead><tbody><?php if(!$kpiOverdueItems):?><tr><td colspan="6">No overdue PM found for this frequency.</td></tr><?php endif;?><?php foreach($kpiOverdueItems as $i=>$item):?><tr><td><?=$i+1?></td><td style="text-align:left;white-space:normal"><?=e($item['name'])?></td><td><?=e($item['code'])?></td><td>WW<?=str_pad((string)$item['week'],2,'0',STR_PAD_LEFT)?></td><td><?=e(date('d/m/Y',strtotime($item['due_date'])))?></td><td><span class="badge f-<?=e($item['frequency'])?>"><?=e($item['frequency'].' – '.frequencyName($item['frequency']))?></span></td></tr><?php endforeach;?></tbody></table></div></section>
<?php endif; ?>
<?php if (isset($kpiShown['callback']) || $kpiMetric === 'simulation'): ?>
<?php $shownCallbackItems = $kpiMetric === 'simulation'
    ? array_filter($kpiCallbackItems, fn($row) => $calendarYear === 2026 && str_starts_with($row['due_date'], '2026-11-'))
    : $kpiCallbackItems; ?>
<section class="panel" style="margin-top:16px"><h3 style="margin-top:0">Callback Details</h3><div class="table-wrap" style="max-height:420px"><table class="due-table" style="min-width:1150px"><thead><tr><th>No.</th><th>Machine</th><th>Equipment ID</th><th>Work Week</th><th>Frequency</th><th>Callback / Status</th><th>Date &amp; Time (IST)</th><th>Updated By</th><th>Action / Remarks</th></tr></thead><tbody><?php if(!$shownCallbackItems):?><tr><td colspan="9">No callback found for this frequency.</td></tr><?php endif;?><?php foreach($shownCallbackItems as $i=>$item):?><tr><td><?=$i+1?></td><td style="text-align:left;white-space:normal"><?=e($item['name'])?></td><td><?=e($item['code'])?></td><td>WW<?=str_pad((string)$item['week'],2,'0',STR_PAD_LEFT)?></td><td><span class="badge f-<?=e($item['frequency'])?>"><?=e($item['frequency'].' – '.frequencyName($item['frequency']))?></span></td><td><?=e($item['callback_no'])?></td><td><?=e($item['updated_at']!==''?date('d/m/Y H:i:s',strtotime($item['updated_at'])):'—')?></td><td><?=e($item['updated_by']?:'—')?></td><td style="text-align:left;white-space:normal;min-width:280px"><?=e($item['remarks']?:'—')?></td></tr><?php endforeach;?></tbody></table></div></section>
<?php endif; ?>
<?php if (isset($kpiShown['completion'])): ?>
<section class="panel" style="margin-top:16px">
 <h3>Completed PM Details</h3>
 <div class="table-wrap" style="max-height:420px"><table class="due-table" style="min-width:900px">
 <thead><tr><th>Machine</th><th>Machine ID</th><th>Workweek</th><th>PM frequency</th><th>Due date</th><th>PM work date</th><th>Completed by</th><th>Remarks</th><th>Record</th></tr></thead>
 <tbody><?php foreach ($kpiCompletionItems as $row): ?>
 <tr><td><?=e($row['name'])?></td><td><?=e($row['code'])?></td><td>WW<?=sprintf('%02d',$row['week'])?></td><td><?=e(frequencyName($row['frequency']))?></td><td><?=e($row['due_date'])?></td><td><?=e($row['completed_on'])?></td><td><?=e($row['technician'])?></td><td style="white-space:normal"><?=e($row['remarks'])?></td><td><a href="?view=records&amp;year=<?=$calendarYear?>&amp;equipment_id=<?=$row['id']?>&amp;record_ww=<?=$row['week']?>">View record</a></td></tr>
 <?php endforeach; ?>
 <?php if (!$kpiCompletionItems): ?><tr><td colspan="9">No completed PMs match these filters.</td></tr><?php endif; ?></tbody>
 </table></div>
</section>
<?php endif; ?>
<?php elseif($view==='profile'):?>
<section class="panel"><h2>My Profile</h2><div style="display:flex;gap:24px;align-items:flex-start;flex-wrap:wrap"><?php if(!empty($currentUser['photo'])):?><img class="approval-photo" style="width:120px;height:120px" src="<?=e($currentUser['photo'])?>" alt="Profile photo"><?php endif;?><form method="post" enctype="multipart/form-data" class="grid" style="max-width:720px;flex:1"><input type="hidden" name="action" value="update_profile"><label class="field">Name<input value="<?=e($currentUser['name'])?>" readonly></label><label class="field">Employee No.<input value="<?=e($currentUser['employee_no'])?>" readonly></label><label class="field">Designation<input value="<?=e($currentUser['designation'])?>" readonly></label><label class="field">Email Address<input type="email" name="email" value="<?=e((string)($currentUser['email']??''))?>" required></label><label class="field full"><span><input type="checkbox" name="email_notifications" value="1" <?=!empty($currentUser['email_notifications'])?'checked':''?>> Receive PM due email notifications</span></label><label class="field full">Upload New Profile Photo<input type="file" name="profile_photo" accept="image/jpeg,image/png,image/webp"><small>Leave blank to keep the current photo. Maximum 2 MB.</small></label><span></span><button>Update Profile</button></form></div></section>
<section class="panel" style="margin-top:16px"><h2>Change My Password</h2><form method="post" class="grid" style="max-width:720px"><input type="hidden" name="action" value="change_own_password"><label class="field full">Current Password<input type="password" name="current_password" required></label><label class="field">New Password<input type="password" name="new_password" minlength="8" required></label><label class="field">Confirm New Password<input type="password" name="confirm_password" minlength="8" required></label><span></span><button>Change Password</button></form></section>
<?php elseif($view==='procedure'):
 $procedures = $data['procedures'] ?? [];
 uasort($procedures, fn($a,$b) => strnatcasecmp($a['title'].' '.$a['machine'], $b['title'].' '.$b['machine']));
 $codesByModel = [];
 foreach ($data['aux_information'] ?? [] as $row) {
     $values = normalizeAuxInformationRow($row['values'] ?? []);
     $modelKey = procedureModelKey($values[7]);
     if ($modelKey !== '' && $values[0] !== '') $codesByModel[$modelKey][] = $values[0];
 }
 foreach ($procedures as &$item) {
     $item['machine_codes'] = $codesByModel[procedureModelKey((string)($item['model'] ?? ''))] ?? [];
 }
 unset($item);
 $procedureFilters = [
     'category' => ['Category', 'All Categories'],
     'code' => ['Machine ID', 'All Machine IDs'],
     'model' => ['Model', 'All Models'],
 ];
 $matchingProcedures = $procedures;
 $filterOptions = $selectedFilters = [];
 foreach ($procedureFilters as $field => $labels) {
     $choices = $field === 'code'
         ? array_merge([], ...array_column($matchingProcedures, 'machine_codes'))
         : array_column($matchingProcedures, $field);
     $values = array_unique(array_filter($choices, fn($value) => $value !== ''));
     natcasesort($values);
     $filterOptions[$field] = $values;
     $requested = $_GET[$field] ?? '';
     $selectedFilters[$field] = in_array($requested, $values, true) ? $requested : '';
     if ($selectedFilters[$field] !== '') {
         $matchingProcedures = array_filter($matchingProcedures, fn($item) => $field === 'code'
             ? in_array($selectedFilters[$field], $item['machine_codes'], true)
             : ($item[$field] ?? '') === $selectedFilters[$field]);
     }
 }
 $procedureFilterQuery = http_build_query(array_filter($selectedFilters, fn($value) => $value !== ''));
 $procedureFilterSuffix = $procedureFilterQuery !== '' ? '&amp;'.e($procedureFilterQuery) : '';
 $selectedProcedure = is_string($_GET['procedure'] ?? null) ? $_GET['procedure'] : '';
 $procedure = $matchingProcedures[$selectedProcedure] ?? null;
 $canEditProcedure = $canManageMachines && $procedure
     && (!$isEngineer || isset($engineerScope['editable_procedure_models'][procedureModelKey($procedure['model'])]));
 $editing = $canEditProcedure && ($_GET['edit'] ?? '') === '1';
 $draft = $editing ? $procedure : [];
 $equipmentOptions = $canManageMachines ? procedureEquipmentOptions($data) : [];
 if ($isEngineer) {
     $equipmentOptions = array_filter($equipmentOptions,
         fn($option) => isset($engineerScope['editable_procedure_models'][procedureModelKey($option['model'])]));
 }
 $selectedEquipment = $draft;
 $procedureFields = ['category'=>'Category', 'machine'=>'Machine Name', 'model'=>'Model'];
?>
<section class="panel">
 <h2>Procedure</h2>
 <?php if (!$procedures): ?><p>No procedures have been enrolled.</p><?php else: ?>
 <form method="get" class="toolbar">
  <input type="hidden" name="view" value="procedure"><input type="hidden" name="year" value="<?=$calendarYear?>">
  <?php foreach ($procedureFilters as $field => [$label, $allLabel]): ?>
  <label for="procedureFilter-<?=e($field)?>"><b><?=e($label)?></b></label>
  <select name="<?=e($field)?>" id="procedureFilter-<?=e($field)?>" onchange="this.form.submit()">
   <option value=""><?=e($allLabel)?></option>
   <?php foreach ($filterOptions[$field] as $value): ?>
   <option value="<?=e($value)?>" <?=$value===$selectedFilters[$field]?'selected':''?>><?=e($value)?></option>
   <?php endforeach; ?>
  </select>
  <?php endforeach; ?>
  <label for="procedureSelect"><b>Select a procedure</b></label>
  <select name="procedure" id="procedureSelect" onchange="this.form.submit()">
   <option value="">Choose a procedure</option>
   <?php foreach ($matchingProcedures as $id => $item): ?>
   <option value="<?=e((string)$id)?>" <?=$id===$selectedProcedure?'selected':''?>><?=e($item['title'].' · '.$item['model'].' · '.$item['machine'].' · '.$item['category'])?></option>
   <?php endforeach; ?>
  </select>
  <noscript><button>Show procedure</button></noscript>
 </form>
 <?php endif; ?>
 <?php if ($procedure): ?>
 <h3><?=e($procedure['title'])?></h3>
 <div class="record-meta">
  <div><b>Model</b><br><?=e($procedure['model'])?></div>
  <div><b>Machine Name</b><br><?=e($procedure['machine'])?></div>
  <div><b>Category</b><br><?=e($procedure['category'])?></div>
  <div><b>Applies to</b><br>All machine IDs with this model</div>
 </div>
 <div class="toolbar">
  <a class="btn" href="?procedure_pdf=<?=e($selectedProcedure)?>" target="_blank" rel="noopener">View Procedure</a>
  <a class="btn secondary" href="?procedure_pdf=<?=e($selectedProcedure)?>&amp;download=1">Download PDF</a>
  <?php if ($canEditProcedure): ?><a class="btn secondary" href="?view=procedure&amp;year=<?=$calendarYear?>&amp;procedure=<?=e($selectedProcedure)?><?=$procedureFilterSuffix?>&amp;edit=1#procedureEditor">Edit</a><?php endif; ?>
  <?php if ($isAdministrator): ?>
  <form method="post" action="?view=procedure&amp;year=<?=$calendarYear?>" onsubmit="return confirm('Delete this procedure for all machine IDs with this model?')">
   <input type="hidden" name="action" value="delete_procedure">
   <input type="hidden" name="pm_form_token" value="<?=e($pmFormToken)?>">
   <input type="hidden" name="procedure_id" value="<?=e($selectedProcedure)?>">
   <input type="hidden" name="edit_token" value="<?=e($procedure['edit_token']??'')?>">
   <button type="submit" class="btn danger">Delete</button>
  </form>
  <?php endif; ?>
 </div>
 <?php endif; ?>
 <?php if ($canManageMachines): ?>
 <div class="toolbar"><a class="btn secondary" href="?export_procedure_pdfs=1">Export All Procedure PDFs (ZIP)</a></div>
 <div id="procedureEditor">
  <h3><?=$editing ? 'Edit Procedure' : 'Enroll Procedure'?></h3>
  <form method="post" action="?view=procedure&amp;year=<?=$calendarYear?>" enctype="multipart/form-data" class="grid" style="max-width:800px">
   <input type="hidden" name="action" value="save_procedure">
   <input type="hidden" name="pm_form_token" value="<?=e($pmFormToken)?>">
   <input type="hidden" name="procedure_id" value="<?=$editing ? e($selectedProcedure) : ''?>">
   <input type="hidden" name="edit_token" value="<?=e($draft['edit_token']??'')?>">
   <label class="field full">Procedure Title<input name="title" maxlength="180" required value="<?=e($draft['title']??'')?>"></label>
   <?php foreach ($procedureFields as $field => $label):
       $values = array_unique(array_column($equipmentOptions, $field));
       natcasesort($values);
       $selectedValue = $selectedEquipment[$field] ?? '';
   ?>
   <label class="field"><?=e($label)?>
    <select name="<?=e($field)?>" data-procedure-field="<?=e($field)?>" required>
     <option value="">Select <?=e($label)?></option>
     <?php foreach ($values as $value): ?>
     <option value="<?=e($value)?>" <?=$value===$selectedValue?'selected':''?>><?=e($value)?></option>
     <?php endforeach; ?>
    </select>
   </label>
   <?php endforeach; ?>
   <?php if (!$equipmentOptions): ?><small class="full">Complete the machine name, model and category in Equipment / Aux Information first.</small><?php endif; ?>
   <label class="field full"><?=$editing ? 'Replacement PDF (optional)' : 'Procedure PDF'?>
    <input type="file" name="procedure_pdf" accept=".pdf,application/pdf" <?=$editing ? '' : 'required'?>>
    <small>Maximum 10 MB, subject to the host upload limit.</small>
   </label>
   <?php if ($editing): ?><a class="btn secondary" href="?view=procedure&amp;year=<?=$calendarYear?>&amp;procedure=<?=e($selectedProcedure)?><?=$procedureFilterSuffix?>">Cancel Edit</a><?php endif; ?>
   <button><?=$editing ? 'Save Revision' : 'Enroll Procedure'?></button>
  </form>
  <script>
   (() => {
    const options = <?=json_encode(array_values($equipmentOptions), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE)?>;
    const [category, machine, model] = document.querySelectorAll('#procedureEditor [data-procedure-field]');
    function setOptions(select, choices, enabled) {
     const selected = select.value;
     const placeholder = select.options[0];
     const values = [...new Set(choices)].sort((a,b) => a.localeCompare(b,undefined,{numeric:true,sensitivity:'base'}));
     select.replaceChildren(placeholder, ...values.map(value => new Option(value, value)));
     select.value = values.includes(selected) ? selected : '';
     select.disabled = !enabled;
    }
    function updateChoices() {
     const categoryOptions = options.filter(option => option.category === category.value);
     setOptions(machine, categoryOptions.map(option => option.machine), category.value !== '');
     const machineOptions = categoryOptions.filter(option => option.machine === machine.value);
     setOptions(model, machineOptions.map(option => option.model), machine.value !== '');
    }
    category.addEventListener('change', updateChoices);
    machine.addEventListener('change', updateChoices);
    model.addEventListener('change', updateChoices);
    updateChoices();
   })();
  </script>
 </div>
 <?php endif; ?>
</section>
<?php elseif($view==='ng_findings' && $canManageMachines):
 $ngMachines = array_column($calendarMachines, null, 'id');
 $ngEquipmentId = max(0, (int)($_GET['ng_equipment'] ?? 0));
 $ngFilter = ($_GET['ng_status'] ?? '') === 'corrected' ? 'corrected' : 'open';
 $ngRows = [];
 $appendFinding = static function (array $log, array $item, string $status, string $remarks, string $link, string $linkLabel) use (&$ngRows, $calendarYear, $ngMachines, $ngEquipmentId): void {
     $machineId = (int)($log['equipment_id'] ?? 0);
     if (($ngEquipmentId && $machineId !== $ngEquipmentId)
         || (int)($log['year'] ?? APP_YEAR) !== $calendarYear || !isset($ngMachines[$machineId])) return;
     $ngRows[] = [
         'code'=>$ngMachines[$machineId]['code'], 'name'=>$ngMachines[$machineId]['name'],
         'week'=>(int)($log['week'] ?? 0), 'frequency'=>(string)($log['frequency'] ?? ''),
         'item'=>(string)($item['item'] ?? ''), 'remarks'=>$remarks, 'status'=>$status,
         'reported'=>(string)($log['created_at'] ?? ''), 'link'=>$link, 'link_label'=>$linkLabel,
     ];
 };
 foreach ($data['logs'] as $log) {
     $checklist = $log['checklist'] ?? [];
     $link = '?'.http_build_query(['view'=>'records','equipment_id'=>(int)$log['equipment_id'],
         'record_ww'=>(int)$log['week'],'year'=>$calendarYear]);
     $callback = $data['qa_reviews'][callbackReviewKey($log)] ?? null;
     $callbackStatus = $callback['status'] ?? '';
     $correctionQueued = $callbackStatus === 'returned'
         || ($callbackStatus === 'pending' && empty($callback['maintenance_completed']));
     $pending = $callbackStatus === 'pending' && !$correctionQueued;
     if ($ngFilter === 'open') {
         $status = $correctionQueued ? 'Callback · Action required' : ($pending ? 'Callback · Pending QA' : 'NG · Action required');
         foreach ($checklist as $item) {
             if (strtoupper(trim((string)($item['result'] ?? ''))) !== 'NG') continue;
             $appendFinding($log, $item, $status, (string)($item['remarks'] ?? ''),
                 $correctionQueued ? '?view=dashboard&year='.$calendarYear : $link,
                 $correctionQueued ? 'Open Callback Queue' : 'Open PM Record');
         }
         continue;
     }

     $currentByItem = [];
     foreach ($checklist as $item) $currentByItem[(string)($item['no'] ?? '').'|'.($item['item'] ?? '')] = $item;
     $shown = [];
     foreach (array_reverse($log['callback_history'] ?? []) as $entry) {
         foreach ($entry['previous_checklist'] ?? [] as $previous) {
             $key = (string)($previous['no'] ?? '').'|'.($previous['item'] ?? '');
             $current = $currentByItem[$key] ?? [];
             if (isset($shown[$key]) || strtoupper(trim((string)($previous['result'] ?? ''))) !== 'NG'
                 || strtoupper(trim((string)($current['result'] ?? ''))) !== 'OK') continue;
             $shown[$key] = true;
             $remarks = (string)($previous['remarks'] ?? '');
             $correction = trim((string)($current['remarks'] ?? '')) ?: (string)($log['last_callback_action'] ?? '');
             if ($correction !== '') $remarks .= "\nCorrection: ".$correction;
             $appendFinding($log, $previous, 'Corrected · OK', $remarks, $link, 'Open PM Record');
         }
     }
 }
 if ($ngFilter === 'open') {
     foreach ($data['qa_reviews'] ?? [] as $review) {
         // Callback reviews are represented by their original PM record.
         if (($review['type'] ?? '') === 'callback' || !in_array($review['status'] ?? '', ['pending','returned'], true)) continue;
         $log = $review['log'] ?? [];
         $returned = $review['status'] === 'returned';
         foreach ($log['checklist'] ?? [] as $item) {
             if (strtoupper(trim((string)($item['result'] ?? ''))) !== 'NG') continue;
             $remarks = (string)($item['remarks'] ?? '');
             $qaComment = (string)($review['review']['comment'] ?? '');
             if ($qaComment !== '') $remarks .= "\nQA: ".$qaComment;
             $appendFinding($log, $item, $returned ? 'Returned by QA' : 'Pending QA', $remarks,
                 $returned ? '?view=dashboard&year='.$calendarYear : '', $returned ? 'Open Callback Queue' : '');
         }
     }
 }
 usort($ngRows, fn($a,$b) => strcmp($b['reported'], $a['reported']));
?>
<section class="panel">
 <h2>PM NG Findings</h2>
 <p>Review checklist items marked NG. For a completed PM, open its record and use <strong>Callback</strong> to record the correction. Items returned by QA can be reopened from the Callback Queue.</p>
 <form method="get" class="toolbar">
  <input type="hidden" name="view" value="ng_findings">
  <label class="field">Calendar year
   <select name="year"><?php foreach (PM_CALENDAR_YEARS as $year): ?>
   <option value="<?=$year?>" <?=$year===$calendarYear?'selected':''?>><?=$year?></option>
   <?php endforeach; ?></select>
  </label>
  <label class="field">Machine ID
   <select name="ng_equipment"><option value="0">All Machine IDs</option>
   <?php foreach ($ngMachines as $id => $machine): ?>
   <option value="<?=(int)$id?>" <?=(int)$id===$ngEquipmentId?'selected':''?>><?=e($machine['code'])?></option>
   <?php endforeach; ?></select>
  </label>
  <label class="field">Findings
   <select name="ng_status"><option value="open" <?=$ngFilter==='open'?'selected':''?>>Open and under review</option><option value="corrected" <?=$ngFilter==='corrected'?'selected':''?>>Corrected to OK</option></select>
  </label>
  <button type="submit" style="align-self:end">Apply Filters</button>
 </form>
 <div class="table-wrap"><table class="due-table ng-table">
  <thead><tr><th>Machine</th><th>Workweek</th><th>Frequency</th><th>NG checklist item</th><th>Remarks</th><th>Status</th><th>Record</th></tr></thead>
  <tbody>
  <?php foreach ($ngRows as $row): ?>
   <tr><td><b><?=e($row['code'])?></b><br><?=e($row['name'])?></td><td>WW<?=sprintf('%02d',$row['week'])?></td><td><?=e(frequencyName($row['frequency']))?></td><td><?=e($row['item'])?></td><td><?=e($row['remarks'])?></td><td><?=e($row['status'])?></td><td><?php if ($row['link'] !== ''): ?><a href="<?=e($row['link'])?>"><?=e($row['link_label'])?></a><?php endif; ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$ngRows): ?><tr><td colspan="7">No findings match these filters.</td></tr><?php endif; ?>
  </tbody>
 </table></div>
</section>
<?php elseif($view==='user_manual'):
 $manuals = $data['user_manuals'] ?? [];
 uasort($manuals, fn($a,$b) => strnatcasecmp($a['title'], $b['title']));
 $manualEditId = $isAdministrator && is_string($_GET['edit_manual'] ?? null) ? $_GET['edit_manual'] : '';
 $manualDraft = $manuals[$manualEditId] ?? null;
?>
<section class="panel">
 <h2>User Manual</h2>
 <p>Open or download e‑PM guides for using the system.</p>
 <?php if ($isAdministrator): ?><a class="btn" href="#manualEditor">Upload Manual</a><?php endif; ?>
 <?php if (!$manuals): ?><p>No user manuals have been uploaded.</p><?php else: ?>
 <div class="table-wrap" style="margin-top:14px">
 <table class="due-table" style="min-width:620px">
  <thead><tr><th>Manual</th><th>Description</th><th>Last updated (IST)</th><th>Actions</th></tr></thead>
  <tbody><?php foreach ($manuals as $id => $manual): ?>
   <tr><td><b><?=e($manual['title'])?></b></td>
    <td style="white-space:pre-wrap;overflow-wrap:anywhere"><?=e($manual['description'])?></td>
    <td><?=e(date('d/m/Y H:i',strtotime($manual['updated_at'])))?></td>
    <td><div class="actions">
     <a class="btn" href="?manual_pdf=<?=e(rawurlencode((string)$id))?>" target="_blank" rel="noopener">View PDF</a>
     <a class="btn secondary" href="?manual_pdf=<?=e(rawurlencode((string)$id))?>&amp;download=1">Download PDF</a>
     <?php if ($isAdministrator): ?>
     <a class="btn secondary" href="?view=user_manual&amp;year=<?=$calendarYear?>&amp;edit_manual=<?=e(rawurlencode((string)$id))?>#manualEditor">Edit</a>
     <form method="post" action="?view=user_manual&amp;year=<?=$calendarYear?>" onsubmit="return confirm('Delete this user manual?')">
      <input type="hidden" name="action" value="delete_manual">
      <input type="hidden" name="pm_form_token" value="<?=e($pmFormToken)?>">
      <input type="hidden" name="manual_id" value="<?=e((string)$id)?>">
      <input type="hidden" name="edit_token" value="<?=e($manual['edit_token'])?>">
      <button type="submit" class="btn danger">Delete</button>
     </form>
     <?php endif; ?>
    </div></td>
   </tr>
  <?php endforeach; ?></tbody>
 </table></div>
 <?php endif; ?>
</section>
<?php if ($isAdministrator): ?>
<section class="panel" id="manualEditor" style="margin-top:16px">
 <h3><?=$manualDraft ? 'Edit User Manual' : 'Upload User Manual'?></h3>
 <form method="post" action="?view=user_manual&amp;year=<?=$calendarYear?>" enctype="multipart/form-data" class="grid" style="max-width:800px">
  <input type="hidden" name="action" value="save_manual">
  <input type="hidden" name="pm_form_token" value="<?=e($pmFormToken)?>">
  <input type="hidden" name="manual_id" value="<?=$manualDraft ? e($manualEditId) : ''?>">
  <input type="hidden" name="edit_token" value="<?=e($manualDraft['edit_token'] ?? '')?>">
  <label class="field full">Title<input name="title" required maxlength="180" value="<?=e($manualDraft['title'] ?? '')?>"></label>
  <label class="field full">Description (optional)<textarea name="description" maxlength="1000" rows="3"><?=e($manualDraft['description'] ?? '')?></textarea></label>
  <label class="field full"><?=$manualDraft ? 'Replacement PDF (optional)' : 'Manual PDF'?>
   <input type="file" name="manual_pdf" accept=".pdf,application/pdf" <?=$manualDraft ? '' : 'required'?>>
   <small>Maximum 10 MB.</small>
  </label>
  <?php if ($manualDraft): ?><a class="btn secondary" href="?view=user_manual&amp;year=<?=$calendarYear?>">Cancel Edit</a><?php endif; ?>
  <button type="submit"><?=$manualDraft ? 'Save Changes' : 'Upload Manual'?></button>
 </form>
</section>
<?php endif; ?>
<?php elseif($view==='about'):?>
<section class="about-page" aria-labelledby="about-heading">
 <h2 id="about-heading">About</h2>
 <section class="panel about-card" aria-labelledby="about-system">
  <h3 id="about-system">Preventive Maintenance Electronic System</h3>
  <p>e‑PM gives Equipment Engineering one place to plan preventive maintenance, carry out standard checks, follow up on findings, and review maintenance performance. Maintenance personnel can see what work is due and record the results against the correct equipment. Engineering and management can use the records and KPI views to track progress and identify recurring issues.</p>
 </section>
 <section class="panel about-card" aria-labelledby="about-workflow">
  <h3 id="about-workflow">How e‑PM Works</h3>
  <ol class="about-steps">
   <li><strong>Plan the work</strong><p>Use Manage Schedule to see when each machine is due. Check the Dashboard for due and overdue work.</p></li>
   <li><strong>Perform and record PM</strong><p>Open the procedure for the machine model, complete the checklist for the scheduled frequency, and record the results.</p></li>
   <li><strong>Follow up on findings</strong><p>Review items marked NG in PM NG Findings. Open the related record and document corrective work in Callback when applicable.</p></li>
   <li><strong>Review completed work</strong><p>Find finalized log sheets in Completed PM Records and use PM KPI to review performance over time.</p></li>
  </ol>
 </section>
 <section class="panel about-card" aria-labelledby="about-features">
  <h3 id="about-features">Key Features</h3>
  <ul class="about-steps">
   <li><strong>Automatic email notifications</strong><p>When email is configured, reminders run at 8:00 a.m. India time for approved users who have a valid email address and notifications enabled. Reminders are scheduled 7 days and 2 days before the due date, then daily from the due date until closure.</p></li>
   <li><strong>Equipment information and station access</strong><p>Look up machine IDs, models, categories, and stations in Equipment / Aux Information. Engineers work with equipment in their approved stations.</p></li>
   <li><strong>Model-based checklists and procedures</strong><p>Machine IDs with the same model can share a checklist and procedure. Users can open or download the procedure PDF for reference.</p></li>
   <li><strong>Completed PM history</strong><p>Filter finalized records by workweek or equipment and print or save individual log sheets as PDFs.</p></li>
   <li><strong>PM KPI trends and goals</strong><p>Review callback, overdue, and completion rates. Filter by frequency and workweek, choose a trend period, and compare results with entered goals. The details below the chart follow the selected filters.</p></li>
   <li><strong>User Manual</strong><p>Open uploaded system guides from the User Manual tab for help using e‑PM.</p></li>
  </ul>
 </section>
 <section class="panel about-card" aria-labelledby="about-details-heading">
  <h3 id="about-details-heading">System Details</h3>
  <dl class="about-details">
   <div><dt>System owner</dt><dd>Equipment Engineering</dd></div>
   <div><dt>Developed by</dt><dd>John Rhyan R. Llamas</dd></div>
   <div><dt>Version</dt><dd>1.0</dd></div>
   <div><dt>Support</dt><dd>Equipment Engineering</dd></div>
  </dl>
 </section>
</section>
<?php elseif($view==='configuration' && $isAdministrator):?>
<section class="panel" style="margin-top:16px" id="qa-settings">
 <h2>System Configuration</h2>
 <h3>QA Approval Settings</h3>
 <form method="post">
  <input type="hidden" name="action" value="save_qa_rules">
  <input type="hidden" name="pm_form_token" value="<?=e($pmFormToken)?>">
  <p>Select when QA approval is required. On Schedule includes PM submitted on or before its due date.</p>
  <?php foreach ($qaRuleLabels as $rule => $label): ?>
  <p><label><input type="checkbox" name="qa_rules[<?=e($rule)?>]" value="1" <?=$qaRules[$rule] ? 'checked' : ''?>> <?=e($label)?></label></p>
  <?php endforeach; ?>
  <button>Save QA Settings</button>
 </form>
</section>
<?php elseif($view==='admin' && $isAdministrator):?>
<?php
$closeoutMonth = max(1, min(11, (int)($_GET['closeout_month'] ?? 1)));
$closeoutPrefix = sprintf('2026-%02d-', $closeoutMonth);
$closeoutCompleted = [];
foreach ($data['logs'] as $log) {
    if ((int)($log['year'] ?? APP_YEAR) === 2026) $closeoutCompleted[$log['equipment_id'].'-'.$log['week']] = true;
}
$closeoutRows = [];
foreach ($data['equipment'] as $equipment) {
    $code = (string)$equipment['code'];
    $schedule = calendarEquipment($equipment, 2026);
    for ($week = 1; $week <= calendarWeekCount(2026); $week++) {
        $key = $equipment['id'].'-'.$week;
        [$frequency, $dueDate] = pmScheduleOccurrence($schedule, 2026, $week);
        if ($frequency === '' || !str_starts_with($dueDate, $closeoutPrefix) || $dueDate > date('Y-m-d')
            || isset($closeoutCompleted[$key])
            || ($closeoutMonth === 1 && ($week !== 4 || !in_array(normalizedMachineId($code), ['WRD-001','OVB-001'], true)))) continue;
        $reviewStatus = $data['qa_reviews']['2026-'.$key]['status'] ?? '';
        $closeoutRows[$key] = ['code'=>$code, 'week'=>$week, 'frequency'=>$frequency, 'due_date'=>$dueDate,
            'qa_open'=>in_array($reviewStatus, ['pending','returned'], true)];
    }
}
uasort($closeoutRows, fn($a,$b) => strcmp($a['due_date'],$b['due_date']) ?: strnatcasecmp($a['code'],$b['code']));
?>
<section class="panel" id="paper-closeout" style="margin-top:16px">
 <h2>2026 Paper PM Closeout</h2>
 <form method="get" action="#paper-closeout" class="toolbar">
  <input type="hidden" name="view" value="admin">
  <input type="hidden" name="year" value="2026">
  <label>Scheduled month <select name="closeout_month">
   <?php for ($month=1; $month<=11; $month++): ?>
   <option value="<?=$month?>" <?=$month===$closeoutMonth?'selected':''?>><?=e(date('F',mktime(0,0,0,$month,1,2026)))?></option>
   <?php endfor; ?>
  </select></label>
  <button type="submit">Show Missing PMs</button>
 </form>
 <?php if ($closeoutRows): ?>
 <form method="post" action="?view=admin&amp;year=2026">
  <input type="hidden" name="action" value="closeout_paper_pm">
  <input type="hidden" name="closeout_month" value="<?=$closeoutMonth?>">
  <div class="table-wrap" style="max-height:460px">
   <table class="due-table">
    <thead><tr><th>Select</th><th>Machine ID</th><th>Work Week</th><th>Frequency</th><th>Scheduled Date</th><th>Actual Work Date</th></tr></thead>
    <tbody>
    <?php foreach ($closeoutRows as $key=>$row): ?>
     <tr>
      <td><?php if (!$row['qa_open']): ?><input type="checkbox" name="closeout_items[]" value="<?=e($key)?>" aria-label="<?=e('Select '.$row['code'].' workweek '.$row['week'])?>"><?php else: ?>Open QA review<?php endif; ?></td>
      <td><?=e($row['code'])?></td><td>WW<?=sprintf('%02d',$row['week'])?></td>
      <td><?=e(frequencyName($row['frequency']))?></td><td><?=e($row['due_date'])?></td>
      <td><?php if (!$row['qa_open']): ?><input type="date" name="work_dates[<?=e($key)?>]" value="<?=$closeoutMonth===1?'2026-01-24':''?>" max="<?=date('Y-m-d')?>" aria-label="<?=e('Actual work date for '.$row['code'].' workweek '.$row['week'])?>"><?php endif; ?></td>
     </tr>
    <?php endforeach; ?>
    </tbody>
   </table>
  </div>
  <p><label><input type="checkbox" name="confirm_paper_pm" value="yes" required> I confirm that each selected PM was performed on the entered date and has a completed paper log sheet.</label></p>
  <button type="submit">Finalize Selected PMs</button>
 </form>
 <?php else: ?><p>No eligible missing PMs for the selected month.</p><?php endif; ?>
</section>
<section class="panel"><h2>PM Email Notifications</h2><p>Automatic due-list emails are sent to approved employees who have a valid email address and enabled notifications, at 8:00 a.m. India time, 7 days before the due date, 2 days before, and daily from the due date until closure. Each email lists the due date.</p><div style="display:flex;gap:12px;flex-wrap:wrap"><form method="post"><input type="hidden" name="action" value="send_test_email"><button class="btn secondary">Send Brevo API Test Email to Admin</button></form><form method="post"><input type="hidden" name="action" value="send_due_email"><button>Send Due Email Now</button></form></div><small>Brevo test recipient: <?=e((string)($currentUser['email']??'No Admin email set — update My Profile first'))?>. The Brevo test works even when there are no due PM items.</small></section>
<section class="panel" id="userAccounts" style="margin-top:16px"><h2>User Enrollment Approval and Accounts</h2><div class="table-wrap" style="max-height:none"><table class="due-table"><thead><tr><th>Photo</th><th>Name</th><th>Employee No.</th><th>Email</th><th>Notify</th><th>Designation</th><th>Station</th><th>Requested</th><th>Status</th><th>Account Actions</th></tr></thead><tbody>
<?php foreach($data['users'] as $user):if((int)$user['id']===(int)$currentUser['id'])continue;?><tr><td><?php if(!empty($user['photo'])):?><img class="approval-photo" src="<?=e($user['photo'])?>" alt="<?=e($user['name'])?> photo"><?php else:?>No photo<?php endif;?></td><td><?=e($user['name'])?></td><td><?=e($user['employee_no'])?></td><td><?=e((string)($user['email']??''))?></td><td><?=!empty($user['email_notifications'])?'Yes':'No'?></td><td><?=e($user['designation'])?></td>
<td><?=e(!empty($user['stations']) ? implode(', ', $user['stations']) : 'Unassigned')?></td>
<td><?=e(date('d/m/Y H:i',strtotime($user['created_at'])))?></td>
<td><span class="badge <?=($user['status']==='approved'?'status-done':($user['status']==='pending'?'f-H':'status-due'))?>"><?=e(ucfirst($user['status']))?></span></td>
<td>
 <div class="actions" style="flex-wrap:wrap">
  <?php if($user['status']==='pending'):?><div class="actions"><form method="post"><input type="hidden" name="action" value="approve_user"><input type="hidden" name="user_id" value="<?=$user['id']?>"><button>Approve</button></form><form method="post"><input type="hidden" name="action" value="reject_user"><input type="hidden" name="user_id" value="<?=$user['id']?>"><button class="btn danger">Reject</button></form></div><?php elseif($user['status']==='approved'):?><form method="post" class="actions" onsubmit="return confirm('Reset this user password?')"><input type="hidden" name="action" value="reset_user_password"><input type="hidden" name="user_id" value="<?=$user['id']?>"><input type="password" name="new_password" minlength="8" placeholder="New password" required><button>Reset Password</button></form><?php endif;?>
  <?php if (($user['role'] ?? '') !== 'admin'): ?>
   <details class="station-editor">
    <summary>Edit</summary>
    <form method="post">
     <input type="hidden" name="action" value="edit_user_account">
     <input type="hidden" name="user_id" value="<?=(int)$user['id']?>">
     <label class="field">Name<input name="full_name" value="<?=e($user['name'])?>" required></label>
     <label class="field">Email<input type="email" name="email" value="<?=e((string)($user['email'] ?? ''))?>"></label>
     <label><input type="checkbox" name="email_notifications" <?=!empty($user['email_notifications']) ? 'checked' : ''?>> Email notifications</label>
     <?php renderUserStationChoices($user['stations'] ?? []); ?>
     <button type="submit">Save Changes</button>
    </form>
   </details>
   <form method="post" onsubmit="return confirm('Permanently delete this account? Existing PM records will be kept.')">
    <input type="hidden" name="action" value="delete_user_account">
    <input type="hidden" name="user_id" value="<?=(int)$user['id']?>">
    <button type="submit" class="btn danger">Delete</button>
   </form>
  <?php endif; ?>
 </div>
</td></tr><?php endforeach;?>
</tbody></table></div></section>
<section class="panel" style="margin-top:16px"><h2>Administrator Password</h2><form method="post" class="grid" style="max-width:720px"><input type="hidden" name="action" value="change_admin_password"><label class="field">Current Password<input type="password" name="current_password" required></label><span></span><label class="field">New Password<input type="password" name="new_password" minlength="8" required></label><label class="field">Confirm New Password<input type="password" name="confirm_password" minlength="8" required></label><span></span><button>Change Password</button></form></section>
<section class="panel" style="margin-top:16px"><h2>Latest Transaction Audit Log</h2><div class="table-wrap" style="max-height:420px"><table class="due-table"><thead><tr><th>Date & Time (IST)</th><th>Employee</th><th>Name</th><th>Action</th><th>Details</th></tr></thead><tbody><?php foreach(array_slice(array_reverse($data['audit_logs']),0,50) as $audit):?><tr><td><?=e(date('d/m/Y H:i:s',strtotime($audit['timestamp'])))?></td><td><?=e((string)$audit['employee_no'])?></td><td><?=e((string)$audit['name'])?></td><td><?=e((string)$audit['action'])?></td><td><?=e((string)$audit['details'])?></td></tr><?php endforeach;?></tbody></table></div></section>
<?php endif;?></main></div>

<?php if($canManageMachines):?><div class="modal" id="auxModal"><div class="modal-box" style="width:min(900px,96vw);max-height:92vh;overflow:auto"><h2 id="auxTitle">Add Equipment / Aux Information</h2><form method="post" class="grid"><input type="hidden" name="action" value="save_aux_information"><input type="hidden" name="id" id="auxId" value="0"><?php foreach($data['aux_headers'] as $fieldIndex=>$header):?><label class="field <?=in_array($fieldIndex,[1,3,8],true)?'full':''?>"><?=e((string)$header)?><input name="values[<?=$fieldIndex?>]" id="auxField<?=$fieldIndex?>" <?=in_array($fieldIndex,[0,4],true)?'autocomplete="off"':''?>>
<?php if ($isEngineer && $fieldIndex === 5): ?>
<select name="values[5]" id="auxAddStation" hidden disabled>
 <option value="">Select Station</option>
 <?php foreach ($engineerStations as $station): ?><option value="<?=e($station)?>"><?=e($station)?></option><?php endforeach; ?>
</select>
<?php endif; ?></label><?php endforeach;?><button type="button" class="btn secondary" onclick="closeModal('auxModal')">Cancel</button><button>Save Information</button></form></div></div><?php endif;?>
<?php if($canManageMachines):?><div class="modal" id="checklistItemModal"><div class="modal-box" style="width:min(760px,96vw)"><h2 id="checklistItemTitle">Add Checklist Item</h2><p id="checklistModelLabel"></p><form method="post" class="grid"><input type="hidden" name="action" value="save_checklist_item"><input type="hidden" name="template_id" id="checklistTemplateId"><input type="hidden" name="item_id" id="checklistItemId" value="0"><label class="field full">Check Item<input name="check_item" id="checklistItemName" required></label><fieldset class="field full"><legend><b>Applicable Frequencies</b></legend><div class="frequency-choices"><?php foreach(['S'=>'Per shift','W'=>'Weekly','M'=>'Monthly','Q'=>'Quarterly','H'=>'Semi-annual','A'=>'Annual'] as $frequency=>$label):?><label><input class="checklist-frequency" type="checkbox" name="frequencies[]" value="<?=$frequency?>"> <?=frequencyCode($frequency)?> – <?=$label?></label><?php endforeach;?></div></fieldset><button type="button" class="btn secondary" onclick="closeModal('checklistItemModal')">Cancel</button><button>Save Checklist Item</button></form></div></div><?php endif;?>
<div class="modal" id="equipmentModal"><div class="modal-box"><h2 id="eqTitle">Add Equipment</h2><form method="post" class="grid"><input type="hidden" name="action" value="save_equipment"><input type="hidden" name="id" id="eqId" value="0"><label class="field full">Equipment Name<input name="name" id="eqName" required></label><label class="field full">Equipment ID<input name="code" id="eqCode" required <?=$isEngineer ? 'readonly' : ''?>></label><fieldset class="field full"><legend><b>Applicable PM Frequencies</b></legend><div class="frequency-choices"><label><input class="eq-frequency" type="checkbox" name="frequencies[]" value="W"> W – Weekly</label><label><input class="eq-frequency" type="checkbox" name="frequencies[]" value="M"> M – Monthly (every 4 weeks)</label><label><input class="eq-frequency" type="checkbox" name="frequencies[]" value="Q"> Q – Quarterly (every 12 weeks)</label><label><input class="eq-frequency" type="checkbox" name="frequencies[]" value="H"> H – Semi-annual (every 26 weeks)</label><label><input class="eq-frequency" type="checkbox" name="frequencies[]" value="A"> A – Annual (52-week slot)</label></div><small>Frequency codes follow the revised Excel calendar: W, M, Q, H and A. At overlaps, Annual takes priority over Semi-annual, Quarterly, Monthly and Weekly.</small></fieldset><label class="field">Enrollment / First Weekly PM Date<input type="date" name="enrollment_date" id="eqEnrollmentDate" value="<?=($calendarYear===$currentIsoYear?date('Y-m-d'):(new DateTimeImmutable())->setISODate($calendarYear,1)->format('Y-m-d'))?>" required></label><label class="field">Starting Work Week<select name="start_week" id="eqStartWeek" required><?php for($ww=1;$ww<=$weekCount;$ww++):?><option value="<?=$ww?>" <?=$ww===(int)date('W')?'selected':''?>>WW<?=str_pad((string)$ww,2,'0',STR_PAD_LEFT)?></option><?php endfor;?></select></label><div class="field full"><small>The date and work week stay aligned. W=1 week, M=4 weeks, Q=12 weeks, H=26 weeks, and A=52 weeks. Saturday is allowed; a Sunday due date advances to Saturday.</small></div><button type="button" class="btn secondary" onclick="closeModal('equipmentModal')">Cancel</button><button>Save and Generate Schedule</button></form></div></div>
<div class="modal" id="loginModal"><div class="modal-box"><h2>User Login</h2><form method="post" class="grid"><input type="hidden" name="action" value="login"><label class="field full">Employee No.<input name="employee_no" autocomplete="username" required></label><label class="field full">Password<input type="password" name="password" autocomplete="current-password" required></label><button type="button" class="btn secondary" onclick="closeModal('loginModal')">Cancel</button><button>Log In</button></form></div></div>
<div class="modal" id="signupModal"><div class="modal-box"><h2>Personnel Enrollment</h2><p>Your request must be approved by the Administrator before login.</p><form method="post" enctype="multipart/form-data" class="grid"><input type="hidden" name="action" value="signup"><label class="field full">Name<input name="name" required></label><label class="field">Employee No.<input name="employee_no" required></label><label class="field">Email Address<input type="email" name="email" required></label><label class="field full"><span><input type="checkbox" name="email_notifications" value="1" checked> Receive PM due email notifications</span></label><label class="field">Designation<select name="designation" required><option value="">Select designation</option><?php foreach (USER_DESIGNATIONS as $option): ?><option value="<?=e($option)?>"><?=e($option)?></option><?php endforeach; ?></select></label><?php renderUserStationChoices(); ?><label class="field full">Personnel Photo (JPG, PNG or WebP; maximum 2 MB)<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required></label><label class="field">Password<input type="password" name="password" minlength="8" autocomplete="new-password" required></label><label class="field">Confirm Password<input type="password" name="confirm_password" minlength="8" autocomplete="new-password" required></label><button type="button" class="btn secondary" onclick="closeModal('signupModal')">Cancel</button><button>Submit for Approval</button></form></div></div>
<div class="modal" id="completeModal"><div class="modal-box" style="width:min(1050px,96vw);max-height:92vh;overflow:auto"><h2>PM Completion Log Sheet</h2><p id="completionLabel"></p><form method="post" class="grid"><input type="hidden" name="action" value="complete_pm"><input type="hidden" name="pm_form_token" value="<?=e($pmFormToken)?>"><input type="hidden" name="return_ww" value="<?=$selectedWeek?>"><input type="hidden" name="id" id="completeId"><input type="hidden" name="week" id="completeWeek"><input type="hidden" name="frequency" id="completeFrequency"><input type="hidden" name="equipment_code" id="completeCode"><input type="hidden" name="callback_key" id="completeCallbackKey" value=""><label class="field">PM Work Date<input type="date" name="completed_on" value="<?=date('Y-m-d')?>" required></label><label class="field">Recorded By<input value="<?=e($currentUser?$currentUser['name'].' ('.$currentUser['employee_no'].')':'Login required')?>" readonly></label><label class="field full">Reference Document #<input name="work_order" value="FF ASM 10" readonly></label><div class="field full" id="checklistSection" style="display:none"><h3 id="checklistTitle">PM Checklist</h3><small id="checklistLevelNote" hidden></small><div class="table-wrap" style="max-height:430px"><table class="due-table" style="min-width:650px"><thead><tr><th>No.</th><th>Check Item</th><th>Result</th><th>Remarks</th></tr></thead><tbody id="checklistBody"></tbody></table></div><small>All displayed items are mandatory. An NG result requires remarks.</small></div><label class="field full">Overall Remarks<textarea name="remarks" rows="3"></textarea></label><button type="button" class="btn secondary" onclick="closeModal('completeModal')">Cancel</button><button>Submit PM Log Sheet</button></form></div></div>
<div class="modal" id="callbackModal"><div class="modal-box" style="width:min(1050px,96vw);max-height:92vh;overflow:auto"><h2>PM Callback Checklist</h2><p id="callbackLabel"></p><form method="post" class="grid"><input type="hidden" name="action" value="callback_pm">
<input type="hidden" name="pm_form_token" value="<?=e($pmFormToken)?>">
<input type="hidden" name="callback_key" id="callbackKey">
<input type="hidden" name="callback_version" id="callbackVersion"><input type="hidden" name="record_index" id="callbackRecordIndex"><input type="hidden" name="equipment_id" id="callbackEquipmentId"><input type="hidden" name="record_ww" id="callbackWorkWeek"><label class="field">Callback Date<input value="<?=date('d/m/Y')?>" readonly></label><label class="field">Updated By<input value="<?=e($currentUser?$currentUser['name'].' ('.$currentUser['employee_no'].')':'Login required')?>" readonly></label><label class="field full">Reference Document #<input value="FF ASM 10" readonly></label><div class="field full"><h3>Update PM Checklist</h3><div class="table-wrap" style="max-height:430px"><table class="due-table" style="min-width:650px"><thead><tr><th>No.</th><th>Check Item</th><th>Result</th><th>Remarks</th></tr></thead><tbody id="callbackChecklistBody"></tbody></table></div><small>Review every item. An NG result requires remarks.</small></div><label class="field full">Action Performed / Callback Remarks<textarea name="callback_action" id="callbackAction" rows="4" placeholder="Describe the problem found and the corrective action performed before returning the machine to production." required></textarea></label><button type="button" class="btn secondary" onclick="closeModal('callbackModal')">Cancel</button><button id="callbackSubmit">Save Callback</button></form></div></div>
<script>
const frequencies=['','W','M','Q','H','A'];
const checklistTemplates=<?=json_encode($data['checklist_templates']??[],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?>;
const equipmentModelMap=<?=json_encode($equipmentModelMap,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?>;
const checklistPrefixModelMap=<?=json_encode(checklistPrefixModelMap(),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?>;
const dueAlarmCount=document.querySelectorAll('#dueTable tbody tr[data-due-alarm="1"]').length;
const soundAlarmButton=document.getElementById('soundAlarmButton');
let overdueSoundEnabled=localStorage.getItem('pmOverdueSoundEnabled')!=='0';
let overdueAlarmTimer=null;
let alarmAudioContext=null;
function updateOverdueAlarmButton(){
 if(!soundAlarmButton)return;
 soundAlarmButton.classList.toggle('sound-alarm-on',overdueSoundEnabled&&dueAlarmCount===0);
 soundAlarmButton.classList.toggle('sound-alarm-alert',overdueSoundEnabled&&dueAlarmCount>0);
 soundAlarmButton.textContent=!overdueSoundEnabled?'Enable Due Alarm':(dueAlarmCount>0?'Mute Due Alarm ('+dueAlarmCount+')':'Due Alarm ON');
 soundAlarmButton.title=overdueSoundEnabled?'Click to mute due and overdue alarms':'Click to enable and test the laptop speaker';
}
async function playOverdueAlarm(testOnly=false){
 if(!overdueSoundEnabled||(!testOnly&&dueAlarmCount===0))return;
 const AudioCtx=window.AudioContext||window.webkitAudioContext;
 if(!AudioCtx)return;
 if(!alarmAudioContext)alarmAudioContext=new AudioCtx();
 if(alarmAudioContext.state==='suspended')await alarmAudioContext.resume();
 const start=alarmAudioContext.currentTime;
 [0,.28,.56].forEach(offset=>{
  const oscillator=alarmAudioContext.createOscillator(),gain=alarmAudioContext.createGain();
  oscillator.type='square';oscillator.frequency.setValueAtTime(880,start+offset);
  gain.gain.setValueAtTime(.0001,start+offset);
  gain.gain.exponentialRampToValueAtTime(.15,start+offset+.02);
  gain.gain.exponentialRampToValueAtTime(.0001,start+offset+.18);
  oscillator.connect(gain);gain.connect(alarmAudioContext.destination);
  oscillator.start(start+offset);oscillator.stop(start+offset+.2);
 });
}
function startOverdueAlarm(){
 if(overdueAlarmTimer)clearInterval(overdueAlarmTimer);
 overdueAlarmTimer=null;
 if(overdueSoundEnabled&&dueAlarmCount>0){playOverdueAlarm();overdueAlarmTimer=setInterval(()=>playOverdueAlarm(),30000)}
 updateOverdueAlarmButton();
}
function toggleOverdueAlarm(){
 overdueSoundEnabled=!overdueSoundEnabled;
 localStorage.setItem('pmOverdueSoundEnabled',overdueSoundEnabled?'1':'0');
 if(!overdueSoundEnabled){if(overdueAlarmTimer)clearInterval(overdueAlarmTimer);overdueAlarmTimer=null}
 else{playOverdueAlarm(true);if(dueAlarmCount>0)overdueAlarmTimer=setInterval(()=>playOverdueAlarm(),30000)}
 updateOverdueAlarmButton();
}
updateOverdueAlarmButton();
if(overdueSoundEnabled&&dueAlarmCount>0){
 const armOverdueAlarm=()=>{startOverdueAlarm();document.removeEventListener('pointerdown',armOverdueAlarm)};
 document.addEventListener('pointerdown',armOverdueAlarm);
}
document.querySelectorAll('button.freq').forEach(btn=>{
 btn.addEventListener('click',async()=>{const previous=btn.dataset.freq;const next=frequencies[(frequencies.indexOf(previous)+1)%frequencies.length];const body=new URLSearchParams({action:'set_frequency',id:btn.dataset.id,week:btn.dataset.week,frequency:next});const r=await fetch(location.href,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded','X-CSRF-Token':document.querySelector('meta[name=\"csrf-token\"]')?.content||''},body});if(r.ok){const result=await r.json();const dateObject=result.due_date?new Date(result.due_date+'T12:00:00'):null;const date=dateObject?dateObject.toLocaleDateString('en-GB',{day:'2-digit'}):'';const fullDate=dateObject?dateObject.toLocaleDateString('en-GB',{day:'2-digit',month:'short',year:'numeric'}):'';btn.classList.remove('f-'+(displayFrequencyCode(previous)||'none'));btn.dataset.freq=next;btn.dataset.dueDate=result.due_date||'';btn.classList.add('f-'+(displayFrequencyCode(next)||'none'));btn.querySelector('.freq-code').textContent=displayFrequencyCode(next)||'+';btn.querySelector('.freq-date').textContent=date;btn.title=next?(frequencyName(next)+(fullDate?' · Perform on '+fullDate:'')):'Not scheduled';}});
});
function frequencyName(f){return {W:'Weekly',M:'Monthly',Q:'Quarterly',H:'Semi-annual',A:'Annual'}[f]||'Not scheduled'}
function displayFrequencyCode(f){return f}
function checklistItemApplies(itemFrequencies,scheduledFrequency){
 const rank={W:1,M:2,Q:3,H:4,A:5},target=rank[scheduledFrequency];
 if(!target)return false;
 const applicable=(itemFrequencies||[]).map(value=>rank[value]).filter(Boolean);
 return applicable.length>0&&Math.min(...applicable)<=target;
}
function openLogin(){document.getElementById('loginModal').classList.add('show')}
function openSignup(){const modal=document.getElementById('signupModal');modal.querySelectorAll('input[name="email"],input[name="photo"]').forEach(input=>input.required=false);modal.classList.add('show')}
function openCompletion(id,week,freq,name,code,callbackKey=''){
 document.getElementById('completeCallbackKey').value=callbackKey||'';
 document.getElementById('completeId').value=id;
 document.getElementById('completeWeek').value=week;
 document.getElementById('completeFrequency').value=freq;
 document.getElementById('completeCode').value=code;
 document.getElementById('completionLabel').textContent=code+' · '+name+' · WW'+String(week).padStart(2,'0')+' · '+frequencyName(freq);
 const section=document.getElementById('checklistSection'),body=document.getElementById('checklistBody');
 body.replaceChildren();
 const normalizedCode=String(code).replace(/\s+/g,'').toUpperCase();
 const prefixMatch=Object.entries(checklistPrefixModelMap).find(([prefix])=>normalizedCode.startsWith(prefix+'-'));
 const modelNumber=(prefixMatch?prefixMatch[1]:'')||equipmentModelMap[normalizedCode.toLowerCase()]||'';
 const template=checklistTemplates.find(row=>String(row.model_number||'').toLowerCase()===String(modelNumber).toLowerCase());
 const applicable=template?(template.items||[]).filter(row=>checklistItemApplies(row.frequencies,freq)):[];
 const levelNote=document.getElementById('checklistLevelNote');
 levelNote.hidden=freq==='W';
 levelNote.textContent='Includes applicable lower-frequency checklist items.';
 if(template&&applicable.length){
  document.getElementById('checklistTitle').textContent=code+' · '+modelNumber+' – '+frequencyName(freq)+' Checklist';
  applicable.forEach((row,index)=>{
   const number=row.id;
   const tr=document.createElement('tr');
   const no=document.createElement('td');no.textContent=index+1;
   const item=document.createElement('td');const strong=document.createElement('b');strong.textContent=row.check_item;item.appendChild(strong);
   const resultCell=document.createElement('td');const select=document.createElement('select');select.name='check_result['+number+']';select.required=true;
   [['','Select'],['OK','OK'],['NG','NG'],['N/A','N/A']].forEach(([value,label])=>{const option=document.createElement('option');option.value=value;option.textContent=label;select.appendChild(option)});
   const remarksCell=document.createElement('td');const remarks=document.createElement('input');remarks.name='check_remarks['+number+']';remarks.placeholder='Required for NG';
   select.addEventListener('change',()=>{remarks.required=select.value==='NG'});resultCell.appendChild(select);remarksCell.appendChild(remarks);
   tr.append(no,item,resultCell,remarksCell);body.appendChild(tr);
  });
  section.style.display='block';
 }else section.style.display='none';
 document.getElementById('completeModal').classList.add('show');
}
function openCallback(record){
 document.getElementById('callbackSubmit').textContent=record.requires_qa?'Assign Callback to Maintenance':'Save Callback Correction';
 document.getElementById('callbackRecordIndex').value=record.record_index;
 document.getElementById('callbackKey').value=record.callback_key;
 document.getElementById('callbackVersion').value=record.callback_version;
 document.getElementById('callbackEquipmentId').value=record.equipment_id;
 document.getElementById('callbackWorkWeek').value=record.week;
 document.getElementById('callbackLabel').textContent=record.equipment_code+' · '+record.equipment_name+' · WW'+String(record.week).padStart(2,'0')+' · '+frequencyName(record.frequency);
 document.getElementById('callbackAction').value='';
 const body=document.getElementById('callbackChecklistBody');body.replaceChildren();
 (record.checklist||[]).forEach((row,index)=>{
  const tr=document.createElement('tr');
  const no=document.createElement('td');no.textContent=row.no||index+1;
  const item=document.createElement('td');const strong=document.createElement('b');strong.textContent=row.item||'';item.appendChild(strong);
  const resultCell=document.createElement('td');const select=document.createElement('select');select.name='callback_result['+index+']';select.required=true;
  [['OK','OK'],['NG','NG'],['N/A','N/A']].forEach(([value,label])=>{const option=document.createElement('option');option.value=value;option.textContent=label;option.selected=value===row.result;select.appendChild(option)});
  const remarksCell=document.createElement('td');const remarks=document.createElement('input');remarks.name='callback_remarks['+index+']';remarks.value=row.remarks||'';remarks.placeholder='Required for NG';remarks.required=select.value==='NG';
  select.addEventListener('change',()=>{remarks.required=select.value==='NG'});resultCell.appendChild(select);remarksCell.appendChild(remarks);
  tr.append(no,item,resultCell,remarksCell);body.appendChild(tr);
 });
 document.getElementById('callbackModal').classList.add('show');
}
function workWeekFromDate(value){if(!value)return 1;const date=new Date(value+'T12:00:00');date.setDate(date.getDate()+4-(date.getDay()||7));const yearStart=new Date(date.getFullYear(),0,1);return Math.ceil((((date-yearStart)/86400000)+1)/7)}
function openEquipment(eq=null){document.getElementById('eqTitle').textContent=eq?'Edit Equipment':'Add Equipment';document.getElementById('eqId').value=eq?eq.id:0;document.getElementById('eqName').value=eq?eq.name:'';document.getElementById('eqCode').value=eq?eq.code:'';const selected=eq?(Array.isArray(eq.planned_frequencies)?eq.planned_frequencies:(eq.planned_frequency?[eq.planned_frequency]:[])):[];document.querySelectorAll('.eq-frequency').forEach(box=>box.checked=selected.includes(box.value));const startDate=eq?(eq.enrolled_on||eq.planned_due_date||'<?=date('Y-m-d')?>'):'<?=date('Y-m-d')?>';document.getElementById('eqEnrollmentDate').value=startDate;document.getElementById('eqStartWeek').value=String(eq&&eq.start_week?eq.start_week:workWeekFromDate(startDate));document.getElementById('equipmentModal').classList.add('show')}
document.getElementById('eqEnrollmentDate').addEventListener('change',event=>{document.getElementById('eqStartWeek').value=String(workWeekFromDate(event.target.value))});
function openAuxInformation(record=null){
 const modal=document.getElementById('auxModal');if(!modal)return;
 document.getElementById('auxTitle').textContent=record?'Edit Equipment / Aux Information':'Add Equipment / Aux Information';
 document.getElementById('auxId').value=record?record.id:0;
 for(let i=0;i<<?=count($data['aux_headers'])?>;i++)document.getElementById('auxField'+i).value=record&&record.values?record.values[i]||'':'';
 const stationSelect = document.getElementById('auxAddStation');
 if (stationSelect) {
  const editing = Boolean(record);
  const stationField = document.getElementById('auxField5');
  stationField.hidden = stationField.disabled = !editing;
  stationField.readOnly = true;
  stationSelect.hidden = stationSelect.disabled = editing;
  stationSelect.required = !editing;
  stationSelect.selectedIndex = stationSelect.options.length === 2 ? 1 : 0;
  document.getElementById('auxField0').readOnly = editing;
  document.getElementById('auxField7').readOnly = editing;
  document.getElementById('auxField0').required = !editing;
  document.getElementById('auxField1').required = !editing;
 }
 modal.classList.add('show');
}
function openChecklistItem(templateId,modelNumber,item=null){const modal=document.getElementById('checklistItemModal');if(!modal)return;document.getElementById('checklistItemTitle').textContent=item?'Edit Checklist Item':'Add Checklist Item';document.getElementById('checklistModelLabel').textContent='Model Number: '+modelNumber;document.getElementById('checklistTemplateId').value=templateId;document.getElementById('checklistItemId').value=item?item.id:0;document.getElementById('checklistItemName').value=item?item.check_item:'';document.querySelectorAll('.checklist-frequency').forEach(box=>box.checked=item&&(item.frequencies||[]).includes(box.value));modal.classList.add('show')}
function printBlankChecklist(id){
 const source=document.getElementById(id);
 if(!source)return;
 const table=source.querySelector('table').cloneNode(true);
 table.className='checklist-print';
 table.querySelector('colgroup')?.remove();
 table.tHead.rows[0].deleteCell(-1);
 ['Result','Remarks'].forEach(label=>{
  const cell=document.createElement('th');cell.textContent=label;table.tHead.rows[0].append(cell);
 });
 for(const row of table.tBodies[0].rows){
  if(row.cells.length===1){row.cells[0].colSpan=5;continue;}
  row.deleteCell(-1);row.insertCell();row.insertCell();
 }
 printExport(source.querySelector('h3').textContent+' — Blank PM Checklist',table);
}
function closeModal(id){document.getElementById(id).classList.remove('show')}
function printRecord(id){printRecordContent(document.getElementById(id),'PM Record')}
function printAllRecords(){printRecordContent(document.getElementById('recordResults'),'PM Records')}
function printRecordContent(source,title){
 if(!source)return;
 const content=source.cloneNode(true);
 // Completed PM sheets are stored in hidden source articles. The
 // cloned root itself also carries display:none, so clear it before printing.
 content.removeAttribute('style');
 content.classList.remove('completed-pm-print-source');
 content.querySelectorAll('.completed-pm-print-source').forEach(element=>{
  element.removeAttribute('style');
  element.classList.remove('completed-pm-print-source');
 });
 content.querySelectorAll('[style]').forEach(element=>{
  if(element.style.display==='none') element.style.removeProperty('display');
 });
 content.querySelectorAll('button').forEach(button=>button.remove());
 content.querySelectorAll('.table-wrap,table').forEach(element=>element.removeAttribute('style'));
 printExport(title,content);
}
function printExport(title,content){
 const popup=window.open('','_blank','width=1200,height=850');
 if(!popup){alert('Please allow pop-ups to export to PDF.');return;}
 const doc=popup.document;
 doc.open();
 doc.write(`<!doctype html><html><head><meta charset="utf-8"><style>
 @page{size:A4 landscape;margin:10mm}
 *{box-sizing:border-box}
 body{margin:0;color:#21191a;font:10pt/1.3 Arial,sans-serif}
 h1,h2,h3,h4{color:#5f171c;margin:0 0 8px;break-after:avoid;overflow-wrap:anywhere}
 h1{font-size:15pt} h2{font-size:12pt} h3,h4{margin-top:8px}
 table{border-collapse:collapse;width:100%;table-layout:fixed;font-size:9pt}
 thead{display:table-header-group}
 th,td{border:1px solid #9e8c8e;padding:4px;text-align:left;vertical-align:top;white-space:pre-wrap;overflow-wrap:anywhere}
 th{background:#f1e5e6;color:#21191a}
 .record-sheet{border:0!important;padding:0!important;margin:0!important}
 .record-sheet+.record-sheet,.schedule-page+.schedule-page{break-before:page}
 .record-meta{display:table;width:100%;table-layout:fixed;margin:8px 0}
 .record-meta>div{display:table-cell;padding:5px;border:1px solid #cfbfc0;white-space:pre-wrap;overflow-wrap:anywhere;font-size:9pt}
 .record-meta>div:empty{display:none}
 .record-sheet .record-meta{display:grid;grid-template-columns:repeat(4,minmax(0,1fr))}
 .record-sheet .record-meta>div{display:block}
 .checklist-print th:nth-child(1),.record-checklist th:nth-child(1){width:6%}
 .checklist-print th:nth-child(2){width:47%}
 .checklist-print th:nth-child(3){width:13%}
 .checklist-print th:nth-child(4),.record-checklist th:nth-child(3){width:10%}
 .record-checklist th:nth-child(2){width:47%}
 .record-checklist td{min-width:0!important}
 .aux-print th:first-child{width:4%}
 .aux-print th:nth-child(3),.aux-print th:nth-child(9){width:14%}
 .schedule-report th,.schedule-report td{padding:3px;vertical-align:middle;text-align:center;font-size:8.5pt}
 .schedule-report td:nth-child(2),.schedule-report th:nth-child(2){text-align:left}
 .schedule-report .number-col{width:4%}
 .schedule-report .machine-col{width:21%}
 .schedule-report .id-col{width:10%}
 .schedule-report .frequency-col{width:9%}
 .schedule-report .daily-total td{font-weight:bold;background:#f6eee8}
 </style></head><body></body></html>`);
 doc.close();
 doc.title=title;
 const heading=doc.createElement('h1');heading.textContent=title;
 doc.body.append(heading,doc.importNode(content,true));
 popup.focus();setTimeout(()=>popup.print(),250);
}
document.querySelectorAll('.modal').forEach(m=>m.addEventListener('click',e=>{if(e.target===m)m.classList.remove('show')}));
const scheduleSearch=document.getElementById('search'),dueSearch=document.getElementById('dueSearch'),equipmentFilter=document.getElementById('equipmentFilter');
function applyFilters(){const q=(scheduleSearch||dueSearch)?.value.toLowerCase()||'',code=equipmentFilter?.value||'',table=scheduleSearch?'#scheduleTable':'#dueTable';document.querySelectorAll(table+' tbody tr[data-search]').forEach(r=>r.style.display=(r.dataset.search.includes(q)&&(!code||r.dataset.code===code))?'':'none')}
if(scheduleSearch)scheduleSearch.addEventListener('input',applyFilters);if(dueSearch)dueSearch.addEventListener('input',applyFilters);if(equipmentFilter)equipmentFilter.addEventListener('change',applyFilters);
const completedPmSearch=document.getElementById('completedPmSearch'),completedEquipmentFilter=document.getElementById('completedEquipmentFilter'),completedWeekFilter=document.getElementById('completedWeekFilter');
function applyCompletedPmFilters(){const q=(completedPmSearch?.value||'').toLowerCase(),code=completedEquipmentFilter?.value||'',week=completedWeekFilter?.value||'';let visible=0;document.querySelectorAll('#completedPmTable tbody tr[data-search]').forEach(row=>{const show=row.dataset.search.includes(q)&&(!code||row.dataset.code===code)&&(!week||row.dataset.week===week);row.style.display=show?'':'none';if(show)visible++;});const count=document.getElementById('completedPmCount');if(count)count.textContent=visible+' Completed PM'+(visible===1?'':'s');}
if(completedPmSearch)completedPmSearch.addEventListener('input',applyCompletedPmFilters);if(completedEquipmentFilter)completedEquipmentFilter.addEventListener('change',applyCompletedPmFilters);if(completedWeekFilter)completedWeekFilter.addEventListener('change',applyCompletedPmFilters);
const auxMachineIdFilter=document.getElementById('auxMachineIdFilter'),auxCategoryFilter=document.getElementById('auxCategoryFilter'),auxMachineNameFilter=document.getElementById('auxMachineNameFilter');
function applyAuxFilters(){
 const machineId=auxMachineIdFilter?.value||'',category=auxCategoryFilter?.value||'',machineName=auxMachineNameFilter?.value||'';
 document.querySelectorAll('#auxTable tbody tr').forEach(row=>row.style.display=(!machineId||row.dataset.machineId===machineId)&&(!category||row.dataset.category===category)&&(!machineName||row.dataset.machineName===machineName)?'':'none');
}
function resetAuxFilters(){if(auxMachineIdFilter)auxMachineIdFilter.value='';if(auxCategoryFilter)auxCategoryFilter.value='';if(auxMachineNameFilter)auxMachineNameFilter.value='';applyAuxFilters()}
[auxMachineIdFilter,auxCategoryFilter,auxMachineNameFilter].forEach(filter=>filter?.addEventListener('change',applyAuxFilters));
function filteredAuxTable(){
 const source=document.getElementById('auxTable');if(!source)return null;
 const clone=source.cloneNode(true);let visibleNumber=1;
 Array.from(clone.tBodies[0].rows).forEach(row=>{if(row.style.display==='none')row.remove();else{row.cells[0].textContent=visibleNumber++;row.deleteCell(-1)}});
 clone.tHead.rows[0].deleteCell(-1);clone.removeAttribute('style');clone.removeAttribute('id');return clone;
}
function printAuxInformation(){
 const table=filteredAuxTable();
 if(!table)return;
 table.className='aux-print';
 printExport('Equipment / Aux Information',table);
}
function exportAuxExcel(){
 const table=filteredAuxTable();
 if(!table)return;
 const rows=Array.from(table.rows,row=>Array.from(row.cells,cell=>cell.innerText||cell.textContent));
 downloadExcel('Equipment_Aux_Information_<?=date('Y-m-d')?>.xlsx','Equipment',
  rows,[7,17,36,25,24,24,22,22,32,21]);
}
function scheduleExportData(){
 const table=document.getElementById('scheduleTable');
 const monthly=table.classList.contains('monthly-schedule');
 const headings=Array.from(table.querySelectorAll('[data-export-label]'));
 const labels=headings.map(cell=>cell.dataset.exportLabel);
 const weeks=headings.map(cell=>cell.dataset.weekLabel||'');
 const countRow=monthly?Array.from(table.querySelectorAll('.daily-count td'),cell=>cell.textContent.trim()):null;
 const rows=[];
 for(const tr of table.querySelectorAll('tbody tr[data-search]')){
  if(tr.style.display==='none')continue;
  const cells=Array.from(tr.cells);
  const values=monthly
   ? cells.slice(4).map(cell=>cell.dataset.exportValue)
   : Array.from(tr.querySelectorAll('.freq'),slot=>[slot.dataset.freq,slot.dataset.dueDate].filter(Boolean).join('\n'));
  rows.push([...cells.slice(0,4).map(cell=>cell.textContent.trim()),...values]);
 }
 return {table,monthly,labels,weeks,countRow,rows};
}
function scheduleFileRows(data){
 const rows=[['No.','Equipment Name','Equipment ID','Frequency',...data.labels]];
 if(data.monthly)rows.unshift(['','','','Work week',...data.weeks]);
 if(data.countRow)rows.push(['','','','Machines scheduled',...data.countRow]);
 return rows.concat(data.rows);
}
function printSchedule(){
 const {table,monthly,labels,weeks,countRow,rows}=scheduleExportData();
 const report=document.createElement('div');
 const title=monthly?document.querySelector('.monthly-schedule')?.closest('section').querySelector('h2')?.textContent
  :'PM Schedule — <?=$calendarYear?>';
 const legend=document.createElement('p');
 legend.textContent='W Weekly · M Monthly · Q Quarterly · H Semi-annual · A Annual';
 report.append(legend);
 const formatDay=new Intl.DateTimeFormat('en-GB',{day:'2-digit',month:'short',timeZone:'UTC'});
 const perPage=monthly?14:10;
 for(let start=0;start<labels.length;start+=perPage){
  const end=Math.min(start+perPage,labels.length);
  const section=document.createElement('section'); section.className='schedule-page';
  const heading=document.createElement('h2');
  heading.textContent=labels[start]+' to '+labels[end-1];
  const grid=document.createElement('table');grid.className='schedule-report';
  const cols=document.createElement('colgroup');
  for(const className of ['number-col','machine-col','id-col','frequency-col']){
   const col=document.createElement('col');col.className=className;cols.append(col);
  }
  const dates=document.createElement('col');dates.span=end-start;cols.append(dates);grid.append(cols);
  const head=grid.createTHead(),body=grid.createTBody();
  function addRow(group,values,header=false){
   const row=group.insertRow();
   for(const value of values){
    const cell=document.createElement(header?'th':'td');
    cell.textContent=value??'';row.append(cell);
   }
   return row;
  }
  if(monthly){
   const weekRow=head.insertRow();
   const label=document.createElement('th');label.colSpan=4;label.textContent='Work week';weekRow.append(label);
   for(let i=start;i<end;){
    let next=i+1;
    while(next<end&&weeks[next]===weeks[i])next++;
    const cell=document.createElement('th');cell.colSpan=next-i;cell.textContent=weeks[i];weekRow.append(cell);i=next;
   }
  }
  const headings=labels.slice(start,end).map(label=>monthly?formatDay.format(new Date(label+'T00:00:00Z')):label);
  addRow(head,['No.','Equipment Name','Equipment ID','Frequency',...headings],true);
  if(countRow)addRow(head,['','','','Machines scheduled',...countRow.slice(start,end)]).className='daily-total';
  for(const row of rows)addRow(body,[...row.slice(0,4),...row.slice(start+4,end+4)]);
  section.append(heading,grid);report.append(section);
 }
 printExport(title||table.dataset.filename,report);
}
function downloadExport(name,type,parts){
 const url=URL.createObjectURL(new Blob(parts,{type}));
 const link=document.createElement('a');link.href=url;link.download=name;link.click();
 setTimeout(()=>URL.revokeObjectURL(url),1000);
}
function exportCsv(){
 const data=scheduleExportData();
 const csv=scheduleFileRows(data).map(row=>row.map(value=>{
  const text=String(value??'').replace(/\n/g,' ');
  const safe=/^[\s]*[=+\-@]/.test(text)?"'"+text:text;
  return '"'+safe.replaceAll('"','""')+'"';
 }).join(',')).join('\r\n');
 downloadExport(data.table.dataset.filename,'text/csv;charset=utf-8',['\ufeff',csv]);
}
function exportScheduleExcel(){
 const data=scheduleExportData();
 downloadExcel(data.table.dataset.filename.replace(/\.csv$/,'.xlsx'),'PM Schedule',scheduleFileRows(data),
  [7,38,18,15,...data.labels.map(()=>data.monthly?16:17)],data.monthly?3:1,4);
}
function downloadExcel(filename,sheetName,rows,widths,headerRows=1,frozenColumns=3){
 const declaration='<'+'?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
 const sheetNS='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
 const relNS='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
 const packageNS='http://schemas.openxmlformats.org/package/2006/relationships';
 const escape=value=>String(value??'').replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F]/g,'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&apos;'}[c]));
 function columnName(index){
  let name='';
  for(let n=index+1;n;n=Math.floor((n-1)/26))name=String.fromCharCode(65+(n-1)%26)+name;
  return name;
 }
 const columns=widths.map((width,i)=>`<col min="${i+1}" max="${i+1}" width="${width}" customWidth="1"/>`).join('');
 const cells=rows.map((row,i)=>{
  const maxLines=Math.max(1,...row.map((value,j)=>String(value??'').split('\n').reduce((lines,part)=>lines+Math.max(1,Math.ceil(part.length/Math.max(5,Math.floor(widths[j]*0.82)))),0)));
  const rowHeight=Math.min(409,Math.max(20,15*maxLines+5));
  const content=row.map((value,j)=>`<c r="${columnName(j)}${i+1}" s="${i<headerRows?1:0}" t="inlineStr"><is><t xml:space="preserve">${escape(value)}</t></is></c>`).join('');
  return `<row r="${i+1}" ht="${rowHeight}" customHeight="1">${content}</row>`;
 }).join('');
 const files={
  '[Content_Types].xml':`<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>`,
  '_rels/.rels':`<Relationships xmlns="${packageNS}"><Relationship Id="rId1" Type="${relNS}/officeDocument" Target="xl/workbook.xml"/></Relationships>`,
  'xl/workbook.xml':`<workbook xmlns="${sheetNS}" xmlns:r="${relNS}"><sheets><sheet name="${escape(sheetName)}" sheetId="1" r:id="rId1"/></sheets></workbook>`,
  'xl/_rels/workbook.xml.rels':`<Relationships xmlns="${packageNS}"><Relationship Id="rId1" Type="${relNS}/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="${relNS}/styles" Target="styles.xml"/></Relationships>`,
  'xl/styles.xml':`<styleSheet xmlns="${sheetNS}"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FF5F171C"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFF1E5E6"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>`,
  'xl/worksheets/sheet1.xml':`<worksheet xmlns="${sheetNS}"><sheetViews><sheetView workbookViewId="0"><pane xSplit="${frozenColumns}" ySplit="${headerRows}" topLeftCell="${columnName(frozenColumns)}${headerRows+1}" activePane="bottomRight" state="frozen"/></sheetView></sheetViews><cols>${columns}</cols><sheetData>${cells}</sheetData></worksheet>`
 };
 // XLSX uses a ZIP container. Store the small worksheet parts without compression.
 const parts=[],directory=[],encoder=new TextEncoder();
 let offset=0,centralSize=0;
 for(const [path,xml] of Object.entries(files)){
  const name=encoder.encode(path),data=encoder.encode(declaration+xml);
  let checksum=0xffffffff;
  for(const byte of data){
   checksum^=byte;
   for(let bit=0;bit<8;bit++)checksum=(checksum>>>1)^((checksum&1)?0xedb88320:0);
  }
  checksum=(checksum^0xffffffff)>>>0;
  const entry=new Uint8Array(30+name.length),local=new DataView(entry.buffer);
  local.setUint32(0,0x04034b50,true);local.setUint16(4,20,true);local.setUint32(14,checksum,true);
  local.setUint32(18,data.length,true);local.setUint32(22,data.length,true);local.setUint16(26,name.length,true);entry.set(name,30);
  const index=new Uint8Array(46+name.length),central=new DataView(index.buffer);
  central.setUint32(0,0x02014b50,true);central.setUint16(4,20,true);central.setUint16(6,20,true);central.setUint32(16,checksum,true);
  central.setUint32(20,data.length,true);central.setUint32(24,data.length,true);central.setUint16(28,name.length,true);
  central.setUint32(42,offset,true);index.set(name,46);
  parts.push(entry,data);directory.push(index);offset+=entry.length+data.length;centralSize+=index.length;
 }
 const end=new Uint8Array(22),footer=new DataView(end.buffer);
 footer.setUint32(0,0x06054b50,true);footer.setUint16(8,directory.length,true);footer.setUint16(10,directory.length,true);
 footer.setUint32(12,centralSize,true);footer.setUint32(16,offset,true);
 downloadExport(filename,'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',[...parts,...directory,end]);
}
document.querySelectorAll('#signupModal input[name="email"],#signupModal input[name="photo"],form input[name="email"]').forEach(input=>input.required=false);
</script></body></html>
