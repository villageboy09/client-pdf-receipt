<?php

ob_start();

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");
header("Content-Type: application/json; charset=utf-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    ob_end_clean();
    http_response_code(200);
    exit();
}

try {

    session_start();
    date_default_timezone_set('Asia/Kolkata');

    require 'config.php';

    if (!isset($conn) || !($conn instanceof mysqli)) {
        throw new Exception("Database connection failed.");
    }

    $conn->set_charset('utf8mb4');

    // =========================
    // USER ID
    // =========================

    $user_id = null;

    if (isset($_SESSION['user_id']) && !empty($_SESSION['user_id'])) {
        $user_id = $_SESSION['user_id'];
    } elseif (isset($_GET['user_id']) && !empty($_GET['user_id'])) {
        $user_id = $_GET['user_id'];
    } else {
        throw new Exception('User ID missing. Please log in again.');
    }

    // =========================
    // PROBLEM ID
    // =========================

    if (!isset($_GET['problem_id']) || !is_numeric($_GET['problem_id'])) {
        throw new Exception('Invalid or missing problem ID.');
    }

    $problem_id = intval($_GET['problem_id']);

    // =========================
    // STAGE ID
    // =========================

    $stage_id = null;

    if (isset($_GET['stage_id']) && is_numeric($_GET['stage_id'])) {
        $stage_id = intval($_GET['stage_id']);
    }

    // =========================
    // COMPANY ID
    // =========================

    if (!isset($_GET['company_id']) || !is_numeric($_GET['company_id'])) {
        throw new Exception('Invalid or missing company ID.');
    }

    $company_id = intval($_GET['company_id']);

    // =========================
    // FETCH PROBLEM DETAILS
    // =========================

    $stmt_problem = $conn->prepare("
        SELECT 
            p.id,
            p.problem_name_en,
            p.problem_name_te,
            p.category,
            GROUP_CONCAT(DISTINCT s.StageName SEPARATOR ', ') AS StageNames,
            GROUP_CONCAT(DISTINCT s.StageName_en SEPARATOR ', ') AS StageNames_en
        FROM rice_problems p
        LEFT JOIN problem_stages ps 
            ON p.id = ps.problem_id
        LEFT JOIN CropStages s 
            ON ps.stage_id = s.StageID
        WHERE p.id = ?
        GROUP BY p.id
    ");

    $stmt_problem->bind_param("i", $problem_id);
    $stmt_problem->execute();

    $result_problem = $stmt_problem->get_result();

    if ($result_problem->num_rows === 0) {
        throw new Exception('Problem not found.');
    }

    $problem = $result_problem->fetch_assoc();

    $stmt_problem->close();

    // =========================
    // FETCH ADVISORY
    // =========================

    $stmt_adv = $conn->prepare("
        SELECT 
            id AS advisory_id,
            problem_id,
            advisory_title_te,
            advisory_title_en,
            symptoms_te,
            symptoms_en
        FROM crop_advisories
        WHERE problem_id = ?
    ");

    $stmt_adv->bind_param("i", $problem_id);
    $stmt_adv->execute();

    $result_adv = $stmt_adv->get_result();

    $advisory = $result_adv->num_rows > 0
        ? $result_adv->fetch_assoc()
        : null;

    $stmt_adv->close();

    $target_advisory_id = $advisory
        ? $advisory['advisory_id']
        : $problem_id;

    // =========================
    // FETCH COMPANY DETAILS
    // =========================

    $stmt_company = $conn->prepare("
        SELECT 
            company_name,
            contact_number,
            email,
            address,
            logo_url
        FROM companies
        WHERE id = ?
    ");

    $stmt_company->bind_param("i", $company_id);
    $stmt_company->execute();

    $result_company = $stmt_company->get_result();

    if ($result_company->num_rows === 0) {
        throw new Exception('Company not found.');
    }

    $company_details = $result_company->fetch_assoc();

    $stmt_company->close();

    // =========================
    // COMPONENTS
    // =========================

    $components = [];

    $base_component_query = "
        SELECT 
            ac.id AS advisory_component_id,
            ac.component_type,
            ac.stage_scope,

            act.component_name_en,
            act.alt_component_name_en,

            act.component_name_te,
            act.alt_component_name_te,

            act.dose_en,
            act.dose_te,

            act.application_method_en,
            act.application_method_te,

            ac.image_url,

            100.00 AS price_per_unit,

            CASE 
                WHEN ac.problem_stage_id IS NOT NULL 
                    THEN 'Stage-Specific'
                ELSE 'General'
            END AS recommendation_type

        FROM advisory_components ac

        JOIN advisory_components_translations act
            ON ac.id = act.component_id
            AND act.language_code = 'en'

        JOIN company_advisory_components cac
            ON ac.id = cac.advisory_component_id

        WHERE ac.advisory_id = ?
        AND cac.company_id = ?
    ";

    // =========================
    // STAGE-SPECIFIC COMPONENTS
    // =========================

    if ($stage_id !== null) {

        $stmt_ps = $conn->prepare("
            SELECT id AS problem_stage_id
            FROM problem_stages
            WHERE problem_id = ?
            AND stage_id = ?
        ");

        $stmt_ps->bind_param("ii", $problem_id, $stage_id);
        $stmt_ps->execute();

        $result_ps = $stmt_ps->get_result();

        $problem_stage_ids = [];

        while ($row = $result_ps->fetch_assoc()) {
            $problem_stage_ids[] = $row['problem_stage_id'];
        }

        $stmt_ps->close();

        if (!empty($problem_stage_ids)) {

            $placeholders = implode(',', array_fill(0, count($problem_stage_ids), '?'));

            $query = "
                SELECT 
                    ac.id AS advisory_component_id,
                    ac.component_type,
                    ac.stage_scope,

                    act.component_name_en,
                    act.alt_component_name_en,

                    act.component_name_te,
                    act.alt_component_name_te,

                    act.dose_en,
                    act.dose_te,

                    act.application_method_en,
                    act.application_method_te,

                    ac.image_url,

                    100.00 AS price_per_unit,

                    CASE 
                        WHEN ac.problem_stage_id IS NOT NULL 
                            THEN 'Stage-Specific'
                        ELSE 'General'
                    END AS recommendation_type

                FROM advisory_components ac

                JOIN advisory_components_translations act
                    ON ac.id = act.component_id
                    AND act.language_code = 'en'

                JOIN company_advisory_components cac
                    ON ac.id = cac.advisory_component_id

                WHERE ac.advisory_id = ?
                AND cac.company_id = ?

                AND (
                    ac.problem_stage_id IN ($placeholders)
                    OR ac.problem_stage_id IS NULL
                )

                ORDER BY
                    CASE 
                        WHEN ac.problem_stage_id IS NOT NULL 
                            THEN 0
                        ELSE 1
                    END,
                    ac.component_type,
                    act.component_name_en
            ";

            $stmt_comp = $conn->prepare($query);

            $types = 'ii' . str_repeat('i', count($problem_stage_ids));

            $params = array_merge(
                [$target_advisory_id, $company_id],
                $problem_stage_ids
            );

            $stmt_comp->bind_param($types, ...$params);

            $stmt_comp->execute();

            $res_comp = $stmt_comp->get_result();

            while ($row = $res_comp->fetch_assoc()) {
                $components[] = $row;
            }

            $stmt_comp->close();
        }

        // FALLBACK

        if (empty($components)) {

            $stmt_comp = $conn->prepare(
                $base_component_query .
                " ORDER BY component_type, act.component_name_en"
            );

            $stmt_comp->bind_param(
                "ii",
                $target_advisory_id,
                $company_id
            );

            $stmt_comp->execute();

            $res_comp = $stmt_comp->get_result();

            while ($row = $res_comp->fetch_assoc()) {
                $components[] = $row;
            }

            $stmt_comp->close();
        }

    } else {

        // ALL COMPONENTS

        $stmt_comp = $conn->prepare(
            $base_component_query .
            " ORDER BY component_type, act.component_name_en"
        );

        $stmt_comp->bind_param(
            "ii",
            $target_advisory_id,
            $company_id
        );

        $stmt_comp->execute();

        $res_comp = $stmt_comp->get_result();

        while ($row = $res_comp->fetch_assoc()) {
            $components[] = $row;
        }

        $stmt_comp->close();
    }

    // =========================
    // TOTAL AMOUNT
    // =========================

    $total_amount = 0;

    foreach ($components as $comp) {
        $total_amount += $comp['price_per_unit'];
    }

    // =========================
    // CURRENT STAGE NAME
    // =========================

    $current_stage_name = null;
    $current_stage_name_en = null;

    if ($stage_id !== null) {

        $stmt_stage = $conn->prepare("
            SELECT 
                StageName,
                StageName_en
            FROM CropStages
            WHERE StageID = ?
        ");

        $stmt_stage->bind_param("i", $stage_id);

        $stmt_stage->execute();

        $result_stage = $stmt_stage->get_result();

        if ($row_stage = $result_stage->fetch_assoc()) {

            $current_stage_name = $row_stage['StageName'];

            $current_stage_name_en = $row_stage['StageName_en'];
        }

        $stmt_stage->close();
    }

    // =========================
    // RECEIPT IDS
    // =========================

    $external_receipt_id =
        'ADV-' .
        $problem_id .
        '-' .
        date('YmdHis') .
        '-' .
        uniqid();

    // =========================
    // INSERT RECEIPT
    // =========================

    $stmt_insert_receipt = $conn->prepare("
        INSERT INTO receipts (
            farmer_user_id,
            total_amount,
            company_id,
            kiosk_id
        )
        VALUES (?, ?, ?, ?)
    ");

    $kiosk_id_placeholder = 'KSK001';

    $stmt_insert_receipt->bind_param(
        "sdis",
        $user_id,
        $total_amount,
        $company_id,
        $kiosk_id_placeholder
    );

    $stmt_insert_receipt->execute();

    $new_receipt_id = $conn->insert_id;

    $stmt_insert_receipt->close();

    // =========================
    // INSERT RECEIPT ITEMS
    // =========================

    $stmt_insert_receipt_items = $conn->prepare("
        INSERT INTO receipt_advisory_items (
            receipt_id,
            advisory_component_id,
            quantity,
            price_per_unit,
            subtotal
        )
        VALUES (?, ?, ?, ?, ?)
    ");

    foreach ($components as $comp) {

        $quantity = 1;

        $price_per_unit = $comp['price_per_unit'];

        $subtotal = $quantity * $price_per_unit;

        $stmt_insert_receipt_items->bind_param(
            "iiidd",
            $new_receipt_id,
            $comp['advisory_component_id'],
            $quantity,
            $price_per_unit,
            $subtotal
        );

        $stmt_insert_receipt_items->execute();
    }

    $stmt_insert_receipt_items->close();

    // =========================
    // PAYLOAD
    // =========================

    $payload = [

        'problem_name_te' =>
            $problem['problem_name_te'] ?? '',

        'problem_name_en' =>
            $problem['problem_name_en'] ?? '',

        'category' =>
            $problem['category'] ?? '',

        'stage' =>
            $current_stage_name
            ?? $problem['StageNames']
            ?? 'General',

        'stage_en' =>
            $current_stage_name_en
            ?? $problem['StageNames_en']
            ?? 'General',

        'symptoms_te' =>
            $advisory['symptoms_te'] ?? '',

        'symptoms_en' =>
            $advisory['symptoms_en'] ?? '',

        'receipt_id' =>
            $external_receipt_id,

        'date' =>
            date('d-m-Y h:i A'),

        'total_amount' =>
            $total_amount,

        'components' =>
            json_encode(
                $components,
                JSON_UNESCAPED_UNICODE
            ),

        'company_name' =>
            $company_details['company_name'] ?? '',

        'company_logo_url' =>
            $company_details['logo_url'] ?? '',

        'company_contact' =>
            $company_details['contact_number'] ?? '',

        'company_email' =>
            $company_details['email'] ?? '',

        'company_address' =>
            $company_details['address'] ?? ''
    ];

    // =========================
    // BUILD URL
    // =========================

    $query_string = http_build_query($payload);

    $vercel_url =
        "https://pdf-generator-official.vercel.app/?"
        . $query_string;

    // =========================
    // RESPONSE
    // =========================

    ob_end_clean();

    echo json_encode([
        'success' => true,
        'url' => $vercel_url,
        'stage_specific' => ($stage_id !== null),
        'components_count' => count($components),
        'db_receipt_id' => $new_receipt_id
    ]);

    exit();

} catch (Exception $e) {

    if (ob_get_length()) {
        ob_end_clean();
    }

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);

    exit();
}

?>