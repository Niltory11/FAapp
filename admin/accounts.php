<?php
include 'includes/header.php';
include '../config/dbcon.php';

$message = '';
$message_type = '';

// Handle form submission for new account
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $account_name = trim($_POST['account_name'] ?? '');
    $account_type = $_POST['account_type'] ?? '';
    $description = trim($_POST['description'] ?? '');
    $opening_amount = (float)($_POST['opening_amount'] ?? 0);
    
    if (empty($account_name) || empty($account_type)) {
        $message = 'Please fill all required fields.';
        $message_type = 'danger';
    } else {
        // Check if account name already exists
        $check_stmt = $conn->prepare("SELECT id FROM accounts WHERE account_name = ?");
        $check_stmt->bind_param("s", $account_name);
        $check_stmt->execute();
        $check_result = $check_stmt->get_result();
        
        if ($check_result->num_rows > 0) {
            $message = 'Account name already exists.';
            $message_type = 'danger';
        } else {
            $stmt = $conn->prepare("INSERT INTO accounts (account_name, account_type, description, balance) VALUES (?, ?, ?, ?)");
            $stmt->bind_param("sssd", $account_name, $account_type, $description, $opening_amount);
            
            if ($stmt->execute()) {
                $message = 'Account added successfully!';
                $message_type = 'success';
                $_POST = array(); // Clear form
            } else {
                $message = 'Error adding account: ' . $conn->error;
                $message_type = 'danger';
            }
            $stmt->close();
        }
        $check_stmt->close();
    }
}

// Show success message for deleted account
if (isset($_GET['deleted']) && $_GET['deleted'] == '1') {
    $message = 'Account deleted successfully!';
    $message_type = 'success';
}

// Get all accounts
$accounts_query = "SELECT * FROM accounts ORDER BY 
    CASE account_type 
        WHEN 'asset' THEN 1
        WHEN 'expense' THEN 2
        WHEN 'revenue' THEN 3
        WHEN 'liability' THEN 4
        WHEN 'capital' THEN 5
        WHEN 'cash' THEN 6
        WHEN 'bank' THEN 7
        ELSE 8
    END, account_name";
$accounts_result = $conn->query($accounts_query);
?>

<div class="container-fluid px-4">
    <h1 class="mt-4">Chart of Accounts</h1>
    <ol class="breadcrumb mb-4">
        <li class="breadcrumb-item"><a href="index.php">Dashboard</a></li>
        <li class="breadcrumb-item active">Accounts</li>
    </ol>
    
    <div class="row">
        <div class="col-xl-4">
            <div class="card mb-4">
                <div class="card-header">
                    <i class="fas fa-plus me-1"></i>
                    Add New Account
                </div>
                <div class="card-body">
                    <?php if ($message): ?>
                        <div class="alert alert-<?php echo $message_type; ?> alert-dismissible fade show" role="alert">
                            <?php echo htmlspecialchars($message); ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    <?php endif; ?>
                    
                    <form method="post" action="">
                        <div class="mb-3">
                            <label for="account_name" class="form-label">Account Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="account_name" name="account_name" 
                                   value="<?php echo htmlspecialchars($_POST['account_name'] ?? ''); ?>" required>
                        </div>
                        
                        <div class="mb-3">
                            <label for="account_type" class="form-label">Account Type <span class="text-danger">*</span></label>
                            <select class="form-select" id="account_type" name="account_type" required>
                                <option value="">Select Account Type</option>
                                <option value="asset" <?php echo ($_POST['account_type'] ?? '') === 'asset' ? 'selected' : ''; ?>>Asset</option>
                                <option value="expense" <?php echo ($_POST['account_type'] ?? '') === 'expense' ? 'selected' : ''; ?>>Expense</option>
                                <option value="revenue" <?php echo ($_POST['account_type'] ?? '') === 'revenue' ? 'selected' : ''; ?>>Revenue</option>
                                <option value="liability" <?php echo ($_POST['account_type'] ?? '') === 'liability' ? 'selected' : ''; ?>>Liability</option>
                                <option value="capital" <?php echo ($_POST['account_type'] ?? '') === 'capital' ? 'selected' : ''; ?>>Capital</option>
                                <option value="cash" <?php echo ($_POST['account_type'] ?? '') === 'cash' ? 'selected' : ''; ?>>Cash</option>
                                <option value="bank" <?php echo ($_POST['account_type'] ?? '') === 'bank' ? 'selected' : ''; ?>>Bank</option>
                            </select>
                        </div>
                        
                        <div class="mb-3">
                            <label for="description" class="form-label">Description</label>
                            <textarea class="form-control" id="description" name="description" rows="3"><?php echo htmlspecialchars($_POST['description'] ?? ''); ?></textarea>
                        </div>
                        
                        <div class="mb-3">
                            <label for="opening_amount" class="form-label">Opening Amount</label>
                            <div class="input-group">
                                <span class="input-group-text">$</span>
                                <input type="number" class="form-control" id="opening_amount" name="opening_amount" 
                                       value="<?php echo htmlspecialchars($_POST['opening_amount'] ?? '0.00'); ?>" step="0.01" min="0">
                            </div>
                            <div class="form-text">Set the initial balance for this account.</div>
                        </div>
                        
                        <div class="d-grid">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save me-1"></i>Add Account
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        
        <div class="col-xl-8">
            <div class="card mb-4">
                <div class="card-header">
                    <i class="fas fa-list me-1"></i>
                    All Accounts
                </div>
                <div class="card-body">
                    <?php if ($accounts_result->num_rows > 0): ?>
                        <div class="table-responsive">
                            <table class="table table-striped table-hover" id="accountsTable">
                                <thead>
                                    <tr>
                                        <th>Account Name</th>
                                        <th>Type</th>
                                        <th>Description</th>
                                        <th>Balance</th>
                                        <th>Status</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php while ($account = $accounts_result->fetch_assoc()): ?>
                                        <tr>
                                            <td class="fw-bold"><?php echo htmlspecialchars($account['account_name']); ?></td>
                                            <td>
                                                <span class="badge bg-<?php 
                                                    echo match($account['account_type']) {
                                                        'cash' => 'success',
                                                        'bank' => 'info',
                                                        'capital' => 'primary',
                                                        'revenue' => 'warning',
                                                        'expense' => 'danger',
                                                        'asset' => 'secondary',
                                                        'liability' => 'dark',
                                                        default => 'light'
                                                    };
                                                ?>">
                                                    <?php echo ucfirst($account['account_type']); ?>
                                                </span>
                                            </td>
                                            <td><?php echo htmlspecialchars($account['description'] ?? ''); ?></td>
                                            <td class="text-end fw-bold">$<?php echo number_format($account['balance'], 2); ?></td>
                                            <td>
                                                <span class="badge bg-<?php echo $account['status'] ? 'success' : 'danger'; ?>">
                                                    <?php echo $account['status'] ? 'Active' : 'Inactive'; ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div class="btn-group" role="group">
                                                    <a href="accounts-edit.php?id=<?php echo $account['id']; ?>" 
                                                       class="btn btn-sm btn-outline-primary" title="Edit">
                                                        <i class="fas fa-edit"></i>
                                                    </a>
                                                    <a href="accounts-delete.php?id=<?php echo $account['id']; ?>" 
                                                       class="btn btn-sm btn-outline-danger" title="Delete"
                                                       onclick="return confirm('Are you sure you want to delete this account?')">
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
                        <div class="text-center text-muted py-4">
                            <i class="fas fa-file-alt fa-3x mb-3"></i>
                            <p>No accounts found.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Initialize DataTable if available
    if (typeof $.fn.DataTable !== 'undefined') {
        $('#accountsTable').DataTable({
            order: [[1, 'asc'], [0, 'asc']],
            pageLength: 25
        });
    }
    
    // Initialize Select2 for account type dropdown
    if (typeof $.fn.select2 !== 'undefined') {
        $('#account_type').select2({
            placeholder: 'Select Account Type',
            allowClear: true,
            width: '100%'
        });
    }
});
</script>

<?php include 'includes/footer.php'; ?> 