'use strict';
// The browser runner must give the PHP answer for every move of fixture.json (php modules/planner/tests/write_fixture.php).
var fs = require('fs');
var path = require('path');
var vm = require('vm');
var ctx = { window: {}, console: console };
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../assets/js/planner.js'), 'utf8'), ctx);
var fx = JSON.parse(fs.readFileSync(path.join(__dirname, 'fixture.json'), 'utf8'));
var model = ctx.window.PlannerEngine.create(fx.formulas, fx.base, {});
var fail = 0;
fx.cases.forEach(function (c) {
  var start = JSON.parse(JSON.stringify(fx.scenario));
  start.locks = fx.locks[c.set];
  var got = model.drag(start, c.row, c.value);
  var bad = Object.keys(c.values).filter(function (k) {
    return Math.abs(Number(got.result.values[k]) - Number(c.values[k])) > 0.02;
  });
  got.result.funds.forEach(function (f) { if (Math.abs(f.amount - c.funds[f.id]) > 0.02) bad.push('fund:' + f.id); });
  if (got.ok !== c.ok) bad.push('ok');
  if (bad.length) {
    fail++;
    console.log('FAIL ' + c.set + ' ' + c.row + '=' + c.value + ': ' + bad.join(', '));
  }
});
console.log(fail ? 'FAILED ' + fail + ' of ' + fx.cases.length : 'ALL OK ' + fx.cases.length + ' moves');
process.exit(fail ? 1 : 0);
