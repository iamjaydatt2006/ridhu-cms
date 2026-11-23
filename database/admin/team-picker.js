/* Ridhu CMS: story team picker (includes/team-picker.php). Filter people and teams, one role per person,
 * add a whole editorial team as contributors, live count of the selection. The checkboxes work without this file. */
(function () {
  'use strict';
  Array.prototype.forEach.call(document.querySelectorAll('[data-team-picker]'), function (tp) {
    if (tp.dataset.ready) return;                      // one set of handlers per picker
    tp.dataset.ready = '1';
    var rows = Array.prototype.slice.call(tp.querySelectorAll('[data-tp-row]'));
    var count = tp.querySelector('[data-tp-count]'), empty = tp.querySelector('[data-tp-empty]'), filter = tp.querySelector('[data-tp-filter]');
    function box(row, role) { return row.querySelector('[data-tp-role="' + role + '"]'); }
    function update() {
      var c = 0, r = 0;
      rows.forEach(function (row) {
        var ci = box(row, 'contributor').checked, ri = box(row, 'reviewer').checked;
        c += ci ? 1 : 0; r += ri ? 1 : 0;
        row.classList.toggle('is-on', ci || ri);
      });
      count.textContent = c + r === 0 ? 'Nobody selected' : (c + r) + ' selected · ' + c + ' contributor' + (c === 1 ? '' : 's') + ', ' + r + ' reviewer' + (r === 1 ? '' : 's');
    }
    document.addEventListener('ridhu-restored', update);   // a recovered working copy set the checkboxes
    tp.addEventListener('change', function (e) {
      var i = e.target;
      if (!i.matches || !i.matches('[data-tp-role]')) return;
      if (i.checked) {                                  // contributor or reviewer, never both
        var other = box(i.closest('[data-tp-row]'), i.getAttribute('data-tp-role') === 'contributor' ? 'reviewer' : 'contributor');
        if (other) other.checked = false;
      }
      update();
    });
    var sel = tp.querySelector('[data-tp-team-select]'), addBtn = tp.querySelector('[data-tp-team-add]');
    function addTeam() {
      if (!sel || !sel.value) { if (sel) sel.focus(); return; }
      var ids = sel.value.split(',').filter(Boolean), added = 0;
      ids.forEach(function (id) {
        var row = tp.querySelector('[data-tp-row][data-id="' + id + '"]');
        if (!row) return;
        var c = box(row, 'contributor'), r = box(row, 'reviewer');
        if (!c.checked && !r.checked) { c.checked = true; added++; }
      });
      var name = sel.options[sel.selectedIndex].text.replace(/\s*\(.*$/, '');
      sel.value = '';
      update();
      if (window.RidhuA11y) RidhuA11y.announce(added ? name + ': ' + added + ' added as contributor' + (added === 1 ? '' : 's') + '.' : 'Everyone in ' + name + ' is already on the story.');
    }
    if (addBtn) addBtn.addEventListener('click', addTeam);
    if (filter) filter.addEventListener('input', function () {
      var q = filter.value.trim().toLowerCase(), shown = 0;
      rows.forEach(function (row) { var ok = !q || row.getAttribute('data-name').indexOf(q) !== -1; row.hidden = !ok; if (ok) shown++; });
      if (sel) Array.prototype.forEach.call(sel.options, function (o, i) { if (i) o.hidden = !!q && o.text.toLowerCase().indexOf(q) === -1; });
      if (empty) empty.hidden = shown !== 0;
    });
    update();
  });
})();
