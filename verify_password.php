<?php
$enteredPassword = 'admin1'; // Replace with the password you are testing
$storedHash = 'NEW_HASH_HERE'; // Replace with the updated hash from the database

if (password_verify($enteredPassword, $storedHash)) {
    echo 'Password is correct!';
} else {
    echo 'Password is incorrect!';
}