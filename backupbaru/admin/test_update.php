<?php
// Silly test to see if we can update a project manually
require '../../api/db.php';
try {
    $gid = 1; // Assume group 1 exists
    $pid = 5102; // From screenshot

    $group = $pdo->query("SELECT * FROM project_groups LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if($group) {
        $gid = $group['id'];
        echo "Found Group ID: $gid<br>";
        
        $project = $pdo->query("SELECT * FROM projects WHERE projectId = $pid")->fetch(PDO::FETCH_ASSOC);
        if($project) {
            echo "Found Project: " . $project['projectId'] . "<br>";
            
            $res = $pdo->exec("UPDATE projects SET groupId = $gid WHERE projectId = $pid");
            echo "Update Result: " . ($res !== false ? $res : 'FALSE') . "<br>";
            
            if ($res === false) {
                echo "Error: ";
                print_r($pdo->errorInfo());
            } else {
                $check = $pdo->query("SELECT groupId FROM projects WHERE projectId = $pid")->fetchColumn();
                echo "Verify groupId in DB: " . var_export($check, true);
            }
        } else {
            echo "Project $pid not found.";
        }
    } else {
        echo "No groups found.";
    }

} catch (Exception $e) {
    echo "Exception: " . $e->getMessage();
}
