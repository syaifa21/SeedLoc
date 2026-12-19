<?php
require '../../api/db.php';
try {
    $projects = $pdo->query("SELECT projectId, activityName, groupId FROM projects LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
    $groups = $pdo->query("SELECT * FROM project_groups LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
    echo "<h3>Projects</h3><pre>" . print_r($projects, true) . "</pre>";
    echo "<h3>Groups</h3><pre>" . print_r($groups, true) . "</pre>";
} catch (Exception $e) {
    echo "Error: " . $e->getMessage();
}
