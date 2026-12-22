<?php
// Entrée de menu : Participants > Para FFTA (visible si une compétition est ouverte)
if (!empty($on)) {
    $ret['PART'][] = MENU_DIVIDER;
    $ret['PART'][] = 'Para FFTA : catégories|' . $CFG->ROOT_DIR . 'Modules/Custom/ParaFFTA/index.php';
}
