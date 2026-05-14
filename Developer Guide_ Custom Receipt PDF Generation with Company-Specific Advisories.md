# Developer Guide: Custom Receipt PDF Generation with Company-Specific Advisories

## 1. Introduction

This guide provides instructions for developers to implement a custom receipt PDF generation system. The system will allow farmers to select advisory components based on a chosen company, and then generate a PDF receipt that includes the selected company's logo, contact information, and the details of the advisory components. This builds upon the existing PHP code for advisory PDF generation and integrates with the newly designed database schema.

## 2. Database Schema Overview

To support this functionality, the following new tables and modifications have been introduced:

*   **`companies`**: A new table to store details of companies providing advisory components (e.g., `company_name`, `contact_number`, `email`, `address`, `logo_url`).
*   **`company_advisory_components`**: A junction table linking `companies` to `advisory_components`, establishing which advisory components each company offers.
*   **`receipts`**: A new table to record general receipt information, including `farmer_user_id`, `company_id`, `receipt_date`, `total_amount`, and `kiosk_id`.
*   **`receipt_advisory_items`**: A new table to detail the individual advisory components included in each `receipt`, linking to `advisory_components`.

For detailed DDL, please refer to `new_schema_design_revised.sql` and `database_schema_design.md`.

## 3. Backend Changes (PHP - `generate_advisory_pdf.php`)

The existing `generate_advisory_pdf.php` script needs to be modified to:

1.  **Receive `company_id`**: The script should accept a `company_id` as an input parameter (e.g., via GET or POST).
2.  **Fetch Company Details**: Retrieve the selected company's information (name, logo URL, contact details) from the `companies` table using the provided `company_id`.
3.  **Filter Advisory Components**: When fetching advisory components, filter them based on the `company_id` using the `company_advisory_components` junction table.
4.  **Store Receipt Data**: After successful PDF generation, store the receipt details in the `receipts` and `receipt_advisory_items` tables.
5.  **Update Vercel Payload**: Include the company's logo URL and contact information in the payload sent to the Vercel PDF generator.

### Proposed PHP Code Modifications:

```php
<?php
// ... (existing code for headers, session, database connection)

try {
    session_start();
    date_default_timezone_set(\'Asia/Kolkata\');
    require \'config.php\';

    if (!isset($conn) || !($conn instanceof mysqli)) {
        throw new Exception("Database connection failed.");
    }
    $conn->set_charset(\'utf8mb4\');

    // ✅ 1. Get user_id
    $user_id = null;
    if (isset($_SESSION[\'user_id\']) && !empty($_SESSION[\'user_id\'])) {
        $user_id = $_SESSION[\'user_id\'];
    } elseif (isset($_GET[\'user_id\']) && !empty($_GET[\'user_id\'])) {
        $user_id = $_GET[\'user_id\'];
    } else {
        throw new Exception(\'User ID missing. Please log in again.\');
    }

    // ✅ 2. Get problem_id, stage_id, and NEW: company_id
    if (!isset($_GET[\'problem_id\']) || !is_numeric($_GET[\'problem_id\'])) {
        throw new Exception(\'Invalid or missing problem ID.\');
    }
    $problem_id = intval($_GET[\'problem_id\']);
    
    $stage_id = null;
    if (isset($_GET[\'stage_id\']) && is_numeric($_GET[\'stage_id\'])) {
        $stage_id = intval($_GET[\'stage_id\']);
    }

    // NEW: Get company_id
    if (!isset($_GET[\'company_id\']) || !is_numeric($_GET[\'company_id\'])) {
        throw new Exception(\'Invalid or missing company ID.\');
    }
    $company_id = intval($_GET[\'company_id\']);

    // ✅ 3. Fetch problem details with stages (no change)
    // ... (existing code for fetching problem details)

    // ✅ 4. Fetch advisory (no change)
    // ... (existing code for fetching advisory)

    // Determine the correct Advisory ID
    $target_advisory_id = $advisory ? $advisory[\'advisory_id\'] : $problem_id;

    // NEW: Fetch Company Details
    $stmt_company = $conn->prepare("
        SELECT company_name, contact_number, email, address, logo_url
        FROM companies
        WHERE id = ?
    ");
    $stmt_company->bind_param("i", $company_id);
    $stmt_company->execute();
    $result_company = $stmt_company->get_result();
    if ($result_company->num_rows === 0) {
        throw new Exception(\'Company not found.\');
    }
    $company_details = $result_company->fetch_assoc();
    $stmt_company->close();

    // ✅ 5. Fetch components - UPDATED TO FILTER BY COMPANY
    $components = [];
    
    // Base query for advisory components, now joining with company_advisory_components
    $base_component_query = "
        SELECT 
            ac.id as advisory_component_id, -- Added to store in receipt_advisory_items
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
            -- Assuming a default price for now, or fetch from a product table if available
            100.00 as price_per_unit, -- Placeholder: Replace with actual price logic
            CASE 
                WHEN ac.problem_stage_id IS NOT NULL THEN \'Stage-Specific\'
                ELSE \'General\'
            END as recommendation_type
        FROM advisory_components ac
        JOIN advisory_components_translations act ON ac.id = act.component_id AND act.language_code = \'en\' -- Assuming English for receipt for now
        JOIN company_advisory_components cac ON ac.id = cac.advisory_component_id
        WHERE ac.advisory_id = ? AND cac.company_id = ?
    ";

    if ($stage_id !== null) {
        // ... (existing logic for stage-specific query, but use base_component_query structure)
        // Ensure problem_stage_id filtering is applied, and company_id is also bound
        // This part needs careful adaptation of the existing logic to include company_id filter
        // For simplicity, let's assume we fetch all components for the advisory and then filter by company
        // A more robust solution would integrate company_id into the stage-specific query directly.

        // For now, let's simplify for the guide and assume the base_component_query is sufficient
        // The actual implementation should combine stage-specific logic with company filtering.

        // Example of how the query might look for stage-specific + company filtering:
        $stmt_ps = $conn->prepare("
            SELECT id as problem_stage_id 
            FROM problem_stages 
            WHERE problem_id = ? AND stage_id = ?
        ");
        $stmt_ps->bind_param("ii", $problem_id, $stage_id);
        $stmt_ps->execute();
        $result_ps = $stmt_ps->get_result();
        $problem_stage_ids = [];
        while ($row = $result_ps->fetch_assoc()) {
            $problem_stage_ids[] = $row[\'problem_stage_id\'];
        }
        $stmt_ps->close();
        
        if (!empty($problem_stage_ids)) {
            $placeholders = implode(\' , \', array_fill(0, count($problem_stage_ids), \'?\'));
            
            $query = "
                SELECT 
                    ac.id as advisory_component_id,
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
                    100.00 as price_per_unit,
                    CASE 
                        WHEN ac.problem_stage_id IS NOT NULL THEN \'Stage-Specific\'
                        ELSE \'General\'
                    END as recommendation_type
                FROM advisory_components ac
                JOIN advisory_components_translations act ON ac.id = act.component_id AND act.language_code = \'en\'
                JOIN company_advisory_components cac ON ac.id = cac.advisory_component_id
                WHERE ac.advisory_id = ? AND cac.company_id = ?
                  AND (
                      ac.problem_stage_id IN ($placeholders)
                      OR ac.problem_stage_id IS NULL
                  )
                ORDER BY 
                    CASE WHEN ac.problem_stage_id IS NOT NULL THEN 0 ELSE 1 END,
                    ac.component_type,
                    act.component_name_en
            ";
            
            $stmt_comp = $conn->prepare($query);
            $types = \'ii\' . str_repeat(\'i\', count($problem_stage_ids));
            $params = array_merge([$target_advisory_id, $company_id], $problem_stage_ids);
            
            $stmt_comp->bind_param($types, ...$params);
            $stmt_comp->execute();
            $res_comp = $stmt_comp->get_result();
            
            while ($row = $res_comp->fetch_assoc()) {
                $components[] = $row;
            }
            $stmt_comp->close();
        }

        // Fallback if no stage-specific components for the company, get general ones for the company
        if (empty($components)) {
            $stmt_comp = $conn->prepare($base_component_query . " ORDER BY component_type, act.component_name_en");
            $stmt_comp->bind_param("ii", $target_advisory_id, $company_id);
            $stmt_comp->execute();
            $res_comp = $stmt_comp->get_result();
            while ($row = $res_comp->fetch_assoc()) {
                $components[] = $row;
            }
            $stmt_comp->close();
        }

    } else {
        // NO STAGE SPECIFIED: Get all components for this advisory and company
        $stmt_comp = $conn->prepare($base_component_query . " ORDER BY component_type, act.component_name_en");
        $stmt_comp->bind_param("ii", $target_advisory_id, $company_id);
        $stmt_comp->execute();
        $res_comp = $stmt_comp->get_result();
        while ($row = $res_comp->fetch_assoc()) {
            $components[] = $row;
        }
        $stmt_comp->close();
    }

    // Calculate total amount for the receipt
    $total_amount = 0;
    foreach ($components as $comp) {
        // Assuming quantity is 1 for each advisory component on the receipt for now
        $total_amount += $comp[\'price_per_unit\']; 
    }

    // ✅ 6. Get current stage name if stage_id provided (no change)
    // ... (existing code)

    // ✅ 7. Generate IDs (receipt_id will be auto-incremented in new table)
    // The receipt_id generated here is for the Vercel app, not the DB primary key
    $external_receipt_id = \'ADV-\' . $problem_id . \'-\' . date(\'YmdHis\') . \'-\' . uniqid();
    
    // ✅ 8. Insert Receipt Record into new tables
    $stmt_insert_receipt = $conn->prepare("
        INSERT INTO receipts (farmer_user_id, total_amount, company_id, kiosk_id)
        VALUES (?, ?, ?, ?)
    ");
    // Assuming kiosk_id can be derived or passed. For now, using a placeholder.
    $kiosk_id_placeholder = \'KSK001\'; // Replace with actual kiosk_id logic
    $stmt_insert_receipt->bind_param("sdis", $user_id, $total_amount, $company_id, $kiosk_id_placeholder);
    $stmt_insert_receipt->execute();
    $new_receipt_id = $conn->insert_id; // Get the auto-generated ID
    $stmt_insert_receipt->close();

    // Insert receipt advisory items
    $stmt_insert_receipt_items = $conn->prepare("
        INSERT INTO receipt_advisory_items (receipt_id, advisory_component_id, quantity, price_per_unit, subtotal)
        VALUES (?, ?, ?, ?, ?)
    ");
    foreach ($components as $comp) {
        $quantity = 1; // Assuming quantity is 1 for each advisory component
        $price_per_unit = $comp[\'price_per_unit\'];
        $subtotal = $quantity * $price_per_unit;
        $stmt_insert_receipt_items->bind_param("iiidd", $new_receipt_id, $comp[\'advisory_component_id\'], $quantity, $price_per_unit, $subtotal);
        $stmt_insert_receipt_items->execute();
    }
    $stmt_insert_receipt_items->close();

    // ✅ 9. Prepare Vercel Payload - UPDATED with company details
    $payload = [
        \'problem_name_te\' => $problem[\'problem_name_te\'] ?? \'\',
        \'problem_name_en\' => $problem[\'problem_name_en\'] ?? \'\',
        \'category\'        => $problem[\'category\'] ?? \'\',
        \'stage\'           => $current_stage_name ?? $problem[\'StageNames\'] ?? \'General\',
        \'stage_en\'        => $current_stage_name_en ?? $problem[\'StageNames_en\'] ?? \'General\',
        \'symptoms_te\'     => $advisory[\'symptoms_te\'] ?? \'\',
        \'symptoms_en\'     => $advisory[\'symptoms_en\'] ?? \'\',
        \'receipt_id\'      => $external_receipt_id,
        \'date\'            => date(\'d-m-Y h:i A\'),
        \'total_amount\'    => $total_amount, // Include total amount
        \'components\'      => json_encode($components, JSON_UNESCAPED_UNICODE),
        // NEW: Company details for PDF
        \'company_name\'    => $company_details[\'company_name\'] ?? \'\',
        \'company_logo_url\' => $company_details[\'logo_url\'] ?? \'\',
        \'company_contact\' => $company_details[\'contact_number\'] ?? \'\',
        \'company_email\'   => $company_details[\'email\'] ?? \'\',
        \'company_address\' => $company_details[\'address\'] ?? \'\'
    ];

    // Build URL
    $query_string = http_build_query($payload);
    $vercel_url = "https://pdf-generator-official.vercel.app/?" . $query_string;

    // ✅ 10. OUTPUT CLEAN JSON
    ob_end_clean(); 
    echo json_encode([
        \'success\' => true, 
        \'url\' => $vercel_url,
        \'stage_specific\' => ($stage_id !== null),
        \'components_count\' => count($components),
        \'db_receipt_id\' => $new_receipt_id // Return the database receipt ID
    ]);
    exit();

} catch (Exception $e) {
    if (ob_get_length()) ob_end_clean();
    http_response_code(500);
    echo json_encode([\'success\' => false, \'error\' => $e->getMessage()]);
    exit();
}
?>
```

### Key Changes in PHP Script:

*   **Input Parameter**: Added `company_id` as a required GET parameter.
*   **Company Data Retrieval**: A new SQL query fetches `company_name`, `contact_number`, `email`, `address`, and `logo_url` from the `companies` table.
*   **Component Filtering**: The query for `advisory_components` is modified to join with `company_advisory_components` and filter by `company_id`. This ensures only components offered by the selected company are retrieved.
*   **Receipt Storage**: New `INSERT` statements are added to populate the `receipts` and `receipt_advisory_items` tables with transaction details.
*   **Vercel Payload**: The `$payload` array now includes `company_name`, `company_logo_url`, `company_contact`, `company_email`, and `company_address` from the fetched company details. It also includes `total_amount`.
*   **Price Placeholder**: A placeholder `price_per_unit` of `100.00` is added to each component. **This should be replaced with actual pricing logic, potentially from a new `company_advisory_pricing` table or similar.**

## 4. Frontend/PDF Generator Changes (Vercel Application)

The Vercel application responsible for generating the PDF will need significant updates to handle the new data and formatting requirements:

1.  **Receive New Payload Data**: The Vercel app must be updated to receive and parse the new `company_name`, `company_logo_url`, `company_contact`, `company_email`, `company_address`, and `total_amount` fields from the URL query string.
2.  **Dynamic Logo Display**: Implement logic to load and display the `company_logo_url` at the top of the receipt. Ensure proper scaling and positioning.
3.  **Company Contact Information**: Display the `company_name`, `company_contact`, `company_email`, and `company_address` prominently on the receipt, typically below the logo or in a header/footer section.
4.  **Receipt Formatting**: Adjust the PDF layout to accommodate the new company branding elements. Ensure that the advisory components are clearly listed, along with their quantity, price per unit, and subtotal, culminating in the `total_amount`.
5.  **Styling**: Apply appropriate CSS (if using HTML-to-PDF generation) to ensure the receipt is professional and readable, reflecting the company's branding where possible.

### Example PDF Layout Considerations:

*   **Header**: Company Logo (left/center), Company Name, Address, Contact Number, Email.
*   **Receipt Details**: Receipt ID, Date, Farmer Name (if available in payload).
*   **Advisory Details**: Problem Name, Stage, Symptoms.
*   **Components Table**: A table listing each advisory component with columns for:
    *   Component Name (English/Telugu)
    *   Dose
    *   Application Method
    *   Quantity
    *   Price per Unit
    *   Subtotal
*   **Total Amount**: Clearly display the `total_amount` at the bottom of the components table.
*   **Footer**: Any legal disclaimers or additional company information.

## 5. Implementation Steps

1.  **Update Database Schema**: Apply the DDL from `new_schema_design_revised.sql` to your database.
2.  **Populate Sample Data**: Run the `populate_companies_and_mappings.sql` script to add sample companies and link advisory components.
3.  **Modify PHP Backend**: Implement the changes in your `generate_advisory_pdf.php` script as outlined in Section 3.
4.  **Update Vercel Frontend**: Modify your Vercel application to consume the new payload data and render the PDF with company-specific branding and detailed receipt items.
5.  **Testing**: Thoroughly test the entire flow, from farmer selection to PDF generation, ensuring all data is correctly displayed and stored.

## 6. Future Enhancements

*   **Dynamic Pricing**: Implement a dedicated `company_advisory_pricing` table to store specific prices for each advisory component offered by each company.
*   **Multi-language Support**: Extend the Vercel app to generate PDFs in different languages based on user preference, utilizing the `_te` fields for Telugu.
*   **User Interface**: Develop a user interface for farmers to select companies and their respective advisory components.
*   **Receipt Management**: Create an interface for viewing and managing generated receipts.

This guide provides a robust framework for developing the requested functionality. By following these steps, your developer can successfully integrate company-specific advisory components into your receipt generation process. 
