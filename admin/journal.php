<?php
include 'includes/header.php';
include '../config/dbcon.php';

$message = '';
$message_type = '';

// Show success message for deleted entry
if (isset($_GET['deleted']) && $_GET['deleted'] == '1') {
    
}

// Get filter parameters
$from_date = $_GET['from_date'] ?? date('Y-m-01'); // First day of current month
$to_date = $_GET['to_date'] ?? date('Y-m-d'); // Today

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $entry_date = $_POST['entry_date'] ?? '';
    $description = trim($_POST['description'] ?? '');
    $entry_type = $_POST['entry_type'] ?? '';
    $debit_accounts = $_POST['debit_accounts'] ?? [];
    $credit_accounts = $_POST['credit_accounts'] ?? [];
    $debit_amounts = $_POST['debit_amounts'] ?? [];
    $credit_amounts = $_POST['credit_amounts'] ?? [];
    
    // Calculate totals
    $total_debit = 0;
    $total_credit = 0;
    
    foreach ($debit_amounts as $amount) {
        $total_debit += floatval($amount);
    }
    
    foreach ($credit_amounts as $amount) {
        $total_credit += floatval($amount);
    }
    
    // Validation
    if (empty($entry_date) || empty($description) || empty($entry_type)) {
        $message = 'Please fill all required fields.';
        $message_type = 'danger';
    } elseif (empty($debit_accounts) || empty($credit_accounts)) {
        $message = 'Please add at least one debit and one credit entry.';
        $message_type = 'danger';
    } elseif ($total_debit <= 0 || $total_credit <= 0) {
        $message = 'Total debit and credit amounts must be greater than 0.';
        $message_type = 'danger';
    } elseif (abs($total_debit - $total_credit) > 0.01) {
        $message = 'Debit and Credit totals must be equal. Current difference: $' . number_format(abs($total_debit - $total_credit), 2);
        $message_type = 'warning';
    } else {
        // Start transaction
        $conn->begin_transaction();
        
        try {
            // Create the main journal entry first
            $stmt = $conn->prepare("INSERT INTO journal_entries (entry_date, description, entry_type, debit_account_id, credit_account_id, amount) VALUES (?, ?, ?, ?, ?, ?)");
            
            // Use the first debit and credit as the main entry
            $main_debit_account = $debit_accounts[0];
            $main_credit_account = $credit_accounts[0];
            $main_amount = $total_debit; // or $total_credit since they're equal
            
            $stmt->bind_param("sssiid", $entry_date, $description, $entry_type, $main_debit_account, $main_credit_account, $main_amount);
            
            if ($stmt->execute()) {
                $journal_entry_id = $conn->insert_id;
                
                // Insert all debit entries
                $debit_stmt = $conn->prepare("INSERT INTO journal_entry_lines (journal_entry_id, account_id, entry_type, amount) VALUES (?, ?, 'debit', ?)");
                foreach ($debit_accounts as $index => $account_id) {
                    $debit_stmt->bind_param("iid", $journal_entry_id, $account_id, $debit_amounts[$index]);
                    $debit_stmt->execute();
                }
                $debit_stmt->close();
                
                // Insert all credit entries
                $credit_stmt = $conn->prepare("INSERT INTO journal_entry_lines (journal_entry_id, account_id, entry_type, amount) VALUES (?, ?, 'credit', ?)");
                foreach ($credit_accounts as $index => $account_id) {
                    $credit_stmt->bind_param("iid", $journal_entry_id, $account_id, $credit_amounts[$index]);
                    $credit_stmt->execute();
                }
                $credit_stmt->close();
                
                $message = 'Journal entry saved successfully!';
                $message_type = 'success';
                
                // Clear form data after successful save
                $_POST = array();
            } else {
                throw new Exception('Error saving journal entry: ' . $conn->error);
            }
            $stmt->close();
            
            $conn->commit();
        } catch (Exception $e) {
            $conn->rollback();
            $message = $e->getMessage();
            $message_type = 'danger';
        }
    }
}

// Get accounts for dropdowns
$accounts_query = "SELECT id, account_name, account_type FROM accounts WHERE status = 1 ORDER BY account_name";
$accounts_result = $conn->query($accounts_query);
$accounts = [];
while ($row = $accounts_result->fetch_assoc()) {
    $accounts[] = $row;
}

// Get recent journal entries with detailed information and date filter
$entries_query = "SELECT je.*, 
                  da.account_name as debit_account_name, 
                  da.account_type as debit_account_type,
                  ca.account_name as credit_account_name,
                  ca.account_type as credit_account_type
                  FROM journal_entries je 
                  JOIN accounts da ON je.debit_account_id = da.id 
                  JOIN accounts ca ON je.credit_account_id = ca.id 
                  WHERE je.entry_date BETWEEN ? AND ?
                  ORDER BY je.entry_date DESC, je.created_at DESC 
                  LIMIT 50";

$entries_stmt = $conn->prepare($entries_query);
$entries_stmt->bind_param("ss", $from_date, $to_date);
$entries_stmt->execute();
$entries_result = $entries_stmt->get_result();

// Get detailed entries for each journal entry
$detailed_entries = [];
if ($entries_result->num_rows > 0) {
    $entry_ids = [];
    while ($row = $entries_result->fetch_assoc()) {
        $entry_ids[] = $row['id'];
    }
    
    if (!empty($entry_ids)) {
        $placeholders = str_repeat('?,', count($entry_ids) - 1) . '?';
        $detailed_query = "SELECT jel.*, a.account_name, a.account_type 
                          FROM journal_entry_lines jel 
                          JOIN accounts a ON jel.account_id = a.id 
                          WHERE jel.journal_entry_id IN ($placeholders) 
                          ORDER BY jel.journal_entry_id, jel.entry_type DESC, jel.amount DESC";
        
        $detailed_stmt = $conn->prepare($detailed_query);
        $detailed_stmt->bind_param(str_repeat('i', count($entry_ids)), ...$entry_ids);
        $detailed_stmt->execute();
        $detailed_result = $detailed_stmt->get_result();
        
        while ($line = $detailed_result->fetch_assoc()) {
            $detailed_entries[$line['journal_entry_id']][] = $line;
        }
        $detailed_stmt->close();
    }
    
    // Reset the entries result pointer
    $entries_result->data_seek(0);
}

// Close the prepared statement
$entries_stmt->close();
?>

<div class="container-fluid px-4">
    <h1 class="mt-4">Journal Entries</h1>
    <ol class="breadcrumb mb-4">
        <li class="breadcrumb-item"><a href="index.php">Dashboard</a></li>
        <li class="breadcrumb-item active">Journal Entries</li>
    </ol>
    
    <div class="row">
        <div class="col-xl-6">
            <div class="card mb-4">
                <div class="card-header">
                    <i class="fas fa-plus me-1"></i>
                    Add New Journal Entry
                </div>
                <div class="card-body">
                    <?php if ($message): ?>
                        <div class="alert alert-<?php echo $message_type; ?> alert-dismissible fade show" role="alert">
                            <?php echo htmlspecialchars($message); ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    <?php endif; ?>
                    
                    <form method="post" action="" id="journalForm">
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="entry_date" class="form-label">Date <span class="text-danger">*</span></label>
                                <input type="date" class="form-control" id="entry_date" name="entry_date" 
                                       value="<?php echo $_POST['entry_date'] ?? date('Y-m-d'); ?>" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="entry_type" class="form-label">Type <span class="text-danger">*</span></label>
                                <select class="form-select" id="entry_type" name="entry_type" required>
                                    <option value="">Select Type</option>
                                    <option value="cash" <?php echo ($_POST['entry_type'] ?? '') === 'cash' ? 'selected' : ''; ?>>Cash</option>
                                    <option value="bank" <?php echo ($_POST['entry_type'] ?? '') === 'bank' ? 'selected' : ''; ?>>Bank</option>
                                </select>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label for="description" class="form-label">Description <span class="text-danger">*</span></label>
                            <textarea class="form-control" id="description" name="description" rows="3" required><?php echo htmlspecialchars($_POST['description'] ?? ''); ?></textarea>
                        </div>
                        
                        <!-- Professional Journal Entry Layout -->
                        <div class="card mb-3">
                            <div class="card-header bg-light">
                                <h6 class="mb-0"><i class="fas fa-balance-scale me-2"></i>Journal Entry Details</h6>
                            </div>
                            <div class="card-body">
                                <!-- Debit Section -->
                                <div class="row mb-3">
                                    <div class="col-12">
                                        <h6 class="text-danger mb-3"><i class="fas fa-arrow-down me-1"></i>DEBIT ENTRIES</h6>
                                    </div>
                                </div>
                                
                                <div id="debit-entries">
                                    <div class="debit-entry row mb-2">
                                        <div class="col-md-6">
                                            <label class="form-label">Debit Account <span class="text-danger">*</span></label>
                                            <select class="form-select debit-account" name="debit_accounts[]" required>
                                                <option value="">Select Debit Account</option>
                                                <?php foreach ($accounts as $account): ?>
                                                    <option value="<?php echo $account['id']; ?>">
                                                        <?php echo htmlspecialchars($account['account_name']); ?> (<?php echo ucfirst($account['account_type']); ?>)
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label">Amount <span class="text-danger">*</span></label>
                                            <div class="input-group">
                                                <span class="input-group-text">$</span>
                                                <input type="number" class="form-control debit-amount" name="debit_amounts[]" 
                                                       step="0.01" min="0.01" required>
                                            </div>
                                        </div>
                                        <div class="col-md-2 d-flex align-items-end">
                                            <button type="button" class="btn btn-outline-danger btn-sm remove-debit" style="display:none;">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="row mb-3">
                                    <div class="col-12">
                                        <button type="button" class="btn btn-outline-primary btn-sm" id="add-debit">
                                            <i class="fas fa-plus me-1"></i>Add Debit Entry
                                        </button>
                                    </div>
                                </div>
                                
                                <!-- Credit Section -->
                                <div class="row mb-3">
                                    <div class="col-12">
                                        <h6 class="text-success mb-3"><i class="fas fa-arrow-up me-1"></i>CREDIT ENTRIES</h6>
                                    </div>
                                </div>
                                
                                <div id="credit-entries">
                                    <div class="credit-entry row mb-2">
                                        <div class="col-md-6">
                                            <label class="form-label">Credit Account <span class="text-danger">*</span></label>
                                            <select class="form-select credit-account" name="credit_accounts[]" required>
                                                <option value="">Select Credit Account</option>
                                                <?php foreach ($accounts as $account): ?>
                                                    <option value="<?php echo $account['id']; ?>">
                                                        <?php echo htmlspecialchars($account['account_name']); ?> (<?php echo ucfirst($account['account_type']); ?>)
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label">Amount <span class="text-danger">*</span></label>
                                            <div class="input-group">
                                                <span class="input-group-text">$</span>
                                                <input type="number" class="form-control credit-amount" name="credit_amounts[]" 
                                                       step="0.01" min="0.01" required>
                                            </div>
                                        </div>
                                        <div class="col-md-2 d-flex align-items-end">
                                            <button type="button" class="btn btn-outline-danger btn-sm remove-credit" style="display:none;">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="row mb-3">
                                    <div class="col-12">
                                        <button type="button" class="btn btn-outline-success btn-sm" id="add-credit">
                                            <i class="fas fa-plus me-1"></i>Add Credit Entry
                                        </button>
                                    </div>
                                </div>
                                
                                <!-- Balance Status -->
                                <div class="row">
                                    <div class="col-12">
                                        <div id="balance_status" class="alert" style="display:none;"></div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <div class="d-grid">
                            <button type="submit" class="btn btn-primary" id="saveBtn">
                                <i class="fas fa-save me-1"></i>Save Entry
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        
        <div class="col-xl-6">
            <div class="card mb-4">
                <div class="card-header">
                    <i class="fas fa-list me-1"></i>
                    Recent Journal Entries
                </div>
                <div class="card-body">
                    <!-- Date Filter Form -->
                    <form method="get" action="" class="mb-3">
                        <div class="row g-2">
                            <div class="col-md-4">
                                <label for="from_date" class="form-label small">From Date</label>
                                <input type="date" class="form-control form-control-sm" id="from_date" name="from_date" 
                                       value="<?php echo htmlspecialchars($from_date); ?>">
                            </div>
                            <div class="col-md-4">
                                <label for="to_date" class="form-label small">To Date</label>
                                <input type="date" class="form-control form-control-sm" id="to_date" name="to_date" 
                                       value="<?php echo htmlspecialchars($to_date); ?>">
                            </div>
                            <div class="col-md-4 d-flex align-items-end">
                                <div class="d-flex gap-2">
                                    <button type="submit" class="btn btn-primary btn-sm">
                                        <i class="fas fa-filter me-1"></i>Filter
                                    </button>
                                    <a href="journal.php" class="btn btn-outline-secondary btn-sm">
                                        <i class="fas fa-times me-1"></i>Clear
                                    </a>
                                </div>
                            </div>
                        </div>
                    </form>
                                         <?php if ($entries_result->num_rows > 0): ?>
                         <div class="table-responsive">
                             <table class="table table-sm table-striped table-hover">
                                 <thead>
                                     <tr>
                                         <th style="width: 12%">Date</th>
                                         <th style="width: 8%">Type</th>
                                         <th style="width: 20%">Description</th>
                                         <th style="width: 45%">Entries</th>
                                         <th style="width: 10%">Total</th>
                                         <th style="width: 5%">Actions</th>
                                     </tr>
                                 </thead>
                                 <tbody>
                                     <?php while ($entry = $entries_result->fetch_assoc()): ?>
                                         <tr>
                                             <td class="align-middle">
                                                 <div class="fw-bold small"><?php echo date('m/d/Y', strtotime($entry['entry_date'])); ?></div>
                                                 <small class="text-muted"><?php echo date('g:i A', strtotime($entry['created_at'])); ?></small>
                                             </td>
                                             <td class="align-middle">
                                                 <span class="badge bg-<?php echo $entry['entry_type'] === 'cash' ? 'success' : 'info'; ?> small">
                                                     <i class="fas fa-<?php echo $entry['entry_type'] === 'cash' ? 'money-bill-wave' : 'university'; ?> me-1"></i>
                                                     <?php echo ucfirst($entry['entry_type']); ?>
                                                 </span>
                                             </td>
                                             <td class="align-middle">
                                                 <div class="fw-bold small"><?php echo htmlspecialchars($entry['description']); ?></div>
                                             </td>
                                             <td class="align-middle">
                                                 <div class="compact-journal-entries">
                                                                                                           <?php 
                                                      $entry_lines = $detailed_entries[$entry['id']] ?? [];
                                                      $total_debit = 0;
                                                      $total_credit = 0;
                                                      
                                                      if (!empty($entry_lines)) {
                                                          // Calculate totals separately
                                                          foreach ($entry_lines as $line) {
                                                              if ($line['entry_type'] === 'debit') {
                                                                  $total_debit += $line['amount'];
                                                              } else {
                                                                  $total_credit += $line['amount'];
                                                              }
                                                          }
                                                          
                                                          // Display entries
                                                          foreach ($entry_lines as $line) {
                                                              $icon = $line['entry_type'] === 'debit' ? '🔻' : '🔺';
                                                              $color_class = $line['entry_type'] === 'debit' ? 'text-danger' : 'text-success';
                                                              ?>
                                                              <div class="entry-line">
                                                                  <span class="<?php echo $color_class; ?> small"><?php echo $icon; ?></span>
                                                                  <span class="account-name small"><?php echo htmlspecialchars($line['account_name']); ?></span>
                                                                  <span class="amount <?php echo $color_class; ?> fw-bold small">$<?php echo number_format($line['amount'], 2); ?></span>
                                                              </div>
                                                              <?php
                                                          }
                                                          
                                                          // Use the balanced amount (should be equal for debits and credits)
                                                          $total_amount = $total_debit; // or $total_credit since they should be equal
                                                      } else {
                                                         // Fallback to main entry if no detailed lines
                                                         ?>
                                                         <div class="entry-line">
                                                             <span class="text-danger small">🔻</span>
                                                             <span class="account-name small"><?php echo htmlspecialchars($entry['debit_account_name']); ?></span>
                                                             <span class="amount text-danger fw-bold small">$<?php echo number_format($entry['amount'], 2); ?></span>
                                                         </div>
                                                         <div class="entry-line">
                                                             <span class="text-success small">🔺</span>
                                                             <span class="account-name small"><?php echo htmlspecialchars($entry['credit_account_name']); ?></span>
                                                             <span class="amount text-success fw-bold small">$<?php echo number_format($entry['amount'], 2); ?></span>
                                                         </div>
                                                         <?php
                                                         $total_amount = $entry['amount'];
                                                     }
                                                     ?>
                                                 </div>
                                             </td>
                                             <td class="align-middle text-center">
                                                 <div class="fw-bold text-primary small">
                                                     $<?php echo number_format($total_amount, 2); ?>
                                                 </div>
                                                 <small class="text-muted">✓</small>
                                             </td>
                                             <td class="align-middle">
                                                 <div class="btn-group-vertical btn-group-sm" role="group">
                                                     <a href="journal-edit.php?id=<?php echo $entry['id']; ?>" 
                                                        class="btn btn-outline-primary btn-sm" title="Edit">
                                                         <i class="fas fa-edit"></i>
                                                     </a>
                                                     <a href="journal-delete.php?id=<?php echo $entry['id']; ?>" 
                                                        class="btn btn-outline-danger btn-sm" title="Delete"
                                                        onclick="return confirm('Delete this entry?')">
                                                         <i class="fas fa-trash"></i>
                                                     </a>
                                                 </div>
                                             </td>
                                         </tr>
                                     <?php endwhile; ?>
                                 </tbody>
                             </table>
                         </div>
                     <?php else: ?>
                         <div class="text-center text-muted py-3">
                             <i class="fas fa-file-alt fa-2x mb-2"></i>
                             <p class="small">No journal entries found for the selected date range.</p>
                             <p class="small text-muted">Date Range: <?php echo date('M d, Y', strtotime($from_date)); ?> - <?php echo date('M d, Y', strtotime($to_date)); ?></p>
                         </div>
                     <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const balanceStatus = document.getElementById('balance_status');
    const saveBtn = document.getElementById('saveBtn');
    
    // Initialize Select2 for entry type dropdown
    if (typeof $.fn.select2 !== 'undefined') {
        $('#entry_type').select2({
            placeholder: 'Select Type',
            allowClear: true,
            width: '100%'
        });
    }
    
    // Function to create a new debit entry
    function createDebitEntry() {
        const debitEntries = document.getElementById('debit-entries');
        const newEntry = document.createElement('div');
        newEntry.className = 'debit-entry row mb-2';
        newEntry.innerHTML = `
            <div class="col-md-6">
                <label class="form-label">Debit Account <span class="text-danger">*</span></label>
                <select class="form-select debit-account" name="debit_accounts[]" required>
                    <option value="">Select Debit Account</option>
                    <?php foreach ($accounts as $account): ?>
                        <option value="<?php echo $account['id']; ?>">
                            <?php echo htmlspecialchars($account['account_name']); ?> (<?php echo ucfirst($account['account_type']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label">Amount <span class="text-danger">*</span></label>
                <div class="input-group">
                    <span class="input-group-text">$</span>
                    <input type="number" class="form-control debit-amount" name="debit_amounts[]" 
                           step="0.01" min="0.01" required>
                </div>
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button type="button" class="btn btn-outline-danger btn-sm remove-debit">
                    <i class="fas fa-trash"></i>
                </button>
            </div>
        `;
        
        debitEntries.appendChild(newEntry);
        
        // Initialize Select2 for new dropdown
        if (typeof $.fn.select2 !== 'undefined') {
            $(newEntry).find('.debit-account').select2({
                placeholder: 'Select Debit Account',
                allowClear: true,
                width: '100%'
            });
        }
        
        // Add event listener for amount change
        $(newEntry).find('.debit-amount').on('input', updateBalanceStatus);
        
        // Add event listener for remove button
        $(newEntry).find('.remove-debit').on('click', function() {
            newEntry.remove();
            updateBalanceStatus();
        });
        
        updateBalanceStatus();
    }
    
    // Function to create a new credit entry
    function createCreditEntry() {
        const creditEntries = document.getElementById('credit-entries');
        const newEntry = document.createElement('div');
        newEntry.className = 'credit-entry row mb-2';
        newEntry.innerHTML = `
            <div class="col-md-6">
                <label class="form-label">Credit Account <span class="text-danger">*</span></label>
                <select class="form-select credit-account" name="credit_accounts[]" required>
                    <option value="">Select Credit Account</option>
                    <?php foreach ($accounts as $account): ?>
                        <option value="<?php echo $account['id']; ?>">
                            <?php echo htmlspecialchars($account['account_name']); ?> (<?php echo ucfirst($account['account_type']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label">Amount <span class="text-danger">*</span></label>
                <div class="input-group">
                    <span class="input-group-text">$</span>
                    <input type="number" class="form-control credit-amount" name="credit_amounts[]" 
                           step="0.01" min="0.01" required>
                </div>
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button type="button" class="btn btn-outline-danger btn-sm remove-credit">
                    <i class="fas fa-trash"></i>
                </button>
            </div>
        `;
        
        creditEntries.appendChild(newEntry);
        
        // Initialize Select2 for new dropdown
        if (typeof $.fn.select2 !== 'undefined') {
            $(newEntry).find('.credit-account').select2({
                placeholder: 'Select Credit Account',
                allowClear: true,
                width: '100%'
            });
        }
        
        // Add event listener for amount change
        $(newEntry).find('.credit-amount').on('input', updateBalanceStatus);
        
        // Add event listener for remove button
        $(newEntry).find('.remove-credit').on('click', function() {
            newEntry.remove();
            updateBalanceStatus();
        });
        
        updateBalanceStatus();
    }
    
    function updateBalanceStatus() {
        let totalDebit = 0;
        let totalCredit = 0;
        
        // Calculate total debit
        document.querySelectorAll('.debit-amount').forEach(function(input) {
            totalDebit += parseFloat(input.value) || 0;
        });
        
        // Calculate total credit
        document.querySelectorAll('.credit-amount').forEach(function(input) {
            totalCredit += parseFloat(input.value) || 0;
        });
        
        const difference = totalDebit - totalCredit;
        
        if (totalDebit === 0 && totalCredit === 0) {
            balanceStatus.style.display = 'none';
            saveBtn.disabled = false;
        } else if (Math.abs(difference) < 0.01) {
            balanceStatus.style.display = 'block';
            balanceStatus.className = 'alert alert-success';
            balanceStatus.innerHTML = `<i class="fas fa-check-circle me-2"></i>Balanced! Total: $${totalDebit.toFixed(2)}`;
            saveBtn.disabled = false;
        } else {
            balanceStatus.style.display = 'block';
            balanceStatus.className = 'alert alert-warning';
            balanceStatus.innerHTML = `<i class="fas fa-exclamation-triangle me-2"></i>Unbalanced! Difference: $${Math.abs(difference).toFixed(2)}`;
            saveBtn.disabled = true;
        }
    }
    
    // Add event listeners for existing entries
    document.querySelectorAll('.debit-amount, .credit-amount').forEach(function(input) {
        input.addEventListener('input', updateBalanceStatus);
    });
    
    // Add event listeners for remove buttons
    document.querySelectorAll('.remove-debit, .remove-credit').forEach(function(button) {
        button.addEventListener('click', function() {
            this.closest('.debit-entry, .credit-entry').remove();
            updateBalanceStatus();
        });
    });
    
    // Add event listeners for add buttons
    document.getElementById('add-debit').addEventListener('click', createDebitEntry);
    document.getElementById('add-credit').addEventListener('click', createCreditEntry);
    
    // Initialize Select2 for existing dropdowns
    if (typeof $.fn.select2 !== 'undefined') {
        $('.debit-account, .credit-account').select2({
            placeholder: 'Select Account',
            allowClear: true,
            width: '100%'
        });
    }
    
    // Initial check
    updateBalanceStatus();
});
</script>

<style>
.compact-journal-entries {
    background: #f8f9fa;
    border-radius: 4px;
    padding: 4px 6px;
    border-left: 3px solid #6c757d;
}

.entry-line {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 1px 0;
    font-size: 0.8rem;
}

.entry-line:first-child {
    border-bottom: 1px solid #dee2e6;
    padding-bottom: 3px;
    margin-bottom: 3px;
}

.account-name {
    flex-grow: 1;
    margin: 0 4px;
}

.amount {
    min-width: 60px;
    text-align: right;
}

.table th {
    background-color: #f8f9fa;
    border-bottom: 2px solid #dee2e6;
    font-weight: 600;
    color: #495057;
}

.table td {
    vertical-align: middle;
    border-color: #e9ecef;
}

.badge {
    font-size: 0.75rem;
    padding: 0.5rem 0.75rem;
}

.btn-group .btn {
    border-radius: 4px !important;
    margin: 0 1px;
}

.card-header {
    background: linear-gradient(135deg, #6c757d 0%, #495057 100%);
    color: white;
    border-bottom: none;
}

.card-header i {
    color: #fff;
}
</style>

<?php include 'includes/footer.php'; ?> 