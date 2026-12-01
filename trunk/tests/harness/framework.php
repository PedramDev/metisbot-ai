<?php
final class MetisBot_Test_Failure extends Exception {}
$GLOBALS['metisbot_tests'] = array();
$GLOBALS['metisbot_assertions'] = 0;
function test_case($name, $fn, $tags = array()) { $GLOBALS['metisbot_tests'][] = array((string)$name, $fn, (array)$tags); }
function fail_test($message) { throw new MetisBot_Test_Failure((string)$message); }
function assert_true($value, $message='Expected true') { $GLOBALS['metisbot_assertions']++; if (!$value) fail_test($message); }
function assert_false($value, $message='Expected false') { $GLOBALS['metisbot_assertions']++; if ($value) fail_test($message); }
function assert_same($expected, $actual, $message='') { $GLOBALS['metisbot_assertions']++; if ($expected !== $actual) fail_test(($message ? $message.' | ' : '').'expected='.var_export($expected,true).' actual='.var_export($actual,true)); }
function assert_equals($expected, $actual, $message='') { $GLOBALS['metisbot_assertions']++; if ($expected != $actual) fail_test(($message ? $message.' | ' : '').'expected='.var_export($expected,true).' actual='.var_export($actual,true)); }
function assert_null($value, $message='Expected null') { assert_same(null,$value,$message); }
function assert_not_null($value, $message='Expected non-null') { $GLOBALS['metisbot_assertions']++; if ($value===null) fail_test($message); }
function assert_contains($needle,$haystack,$message='') { $GLOBALS['metisbot_assertions']++; if (strpos((string)$haystack,(string)$needle)===false) fail_test(($message?$message.' | ':'').'missing '.var_export($needle,true)); }
function assert_not_contains($needle,$haystack,$message='') { $GLOBALS['metisbot_assertions']++; if (strpos((string)$haystack,(string)$needle)!==false) fail_test(($message?$message.' | ':'').'unexpected '.var_export($needle,true)); }
function assert_count($expected,$value,$message='') { assert_same((int)$expected,is_countable($value)?count($value):-1,$message); }
function assert_instance_of($class,$value,$message='') { $GLOBALS['metisbot_assertions']++; if (!($value instanceof $class)) fail_test(($message?$message.' | ':'').'expected instance of '.$class); }
function assert_array_has_key($key,$array,$message='') { $GLOBALS['metisbot_assertions']++; if (!is_array($array)||!array_key_exists($key,$array)) fail_test(($message?$message.' | ':'').'missing key '.$key); }
function assert_matches($pattern,$value,$message='') { $GLOBALS['metisbot_assertions']++; if (!preg_match($pattern,(string)$value)) fail_test(($message?$message.' | ':'').'pattern mismatch '.$pattern.' value='.(string)$value); }
function invoke_private($object,$method,$args=array()) { $r=new ReflectionMethod($object,$method); $r->setAccessible(true); return $r->invokeArgs($object,$args); }
function invoke_private_static($class,$method,$args=array()) { $r=new ReflectionMethod($class,$method); $r->setAccessible(true); return $r->invokeArgs(null,$args); }
function get_private($object,$property) { $r=new ReflectionProperty($object,$property); $r->setAccessible(true); return $r->getValue($object); }
function set_private($object,$property,$value) { $r=new ReflectionProperty($object,$property); $r->setAccessible(true); $r->setValue($object,$value); }
function run_registered_tests() {
  $passed=0;$failed=0;$failedNames=array();
  foreach($GLOBALS['metisbot_tests'] as $t){[$name,$fn,$tags]=$t; try{$fn();$passed++;echo "PASS | {$name}\n";}catch(Throwable $e){$failed++;$failedNames[]=$name;echo "FAIL | {$name} | ".$e->getMessage()."\n";}}
  echo "=== SUMMARY ===\n";
  echo 'tests='.count($GLOBALS['metisbot_tests']).' pass='.$passed.' fail='.$failed.' assertions='.$GLOBALS['metisbot_assertions']."\n";
  if($failed){echo 'FAILED_TESTS='.implode(' | ',$failedNames)."\nRESULT=FAIL\n";return 1;} echo "RESULT=PASS\n"; return 0;
}
