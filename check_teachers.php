<?php
$c = new mysqli('localhost', 'root', '', 'ftvi_sys');
$q = "SELECT a.course_id, GROUP_CONCAT(a.teacher_id) as tids, GROUP_CONCAT(a.suspended) as susp 
      FROM assign_teachers_courses a 
      WHERE a.course_id IN (215, 230)
      GROUP BY a.course_id";
$res = $c->query($q);
echo "Assignments for 215, 230:\n";
while($row = $res->fetch_assoc()) print_r($row);
?>
