/* StaXX — the compose file model.
 * Copyright 2026, StaXX contributors. GPL-2.0.
 *
 * Reads a compose file well enough to draw a form from it, and edits it well
 * enough to write one back without spoiling it. Plain browser JavaScript, no
 * libraries — Unraid ships no YAML parser for PHP either, so this is the only
 * place the work can happen.
 *
 * THE ONE IDEA THIS FILE IS BUILT ON
 *
 *   The document IS its array of source lines. Every node is a pair of indices
 *   into that array. Serialising is lines.join('\n'). There is no code path
 *   that rebuilds the file from the tree.
 *
 * That is what makes the project's second rule — never destroy a hand-authored
 * file — true by construction rather than by care. Comments, blank lines, key
 * order, quoting and indentation are not "preserved"; they are simply never
 * touched, because nothing ever regenerates the text they live in. An edit
 * replaces a span of characters inside one line and leaves the rest of that
 * line, including any comment after it, exactly where it was.
 *
 * WHAT IT REFUSES TO DO
 *
 * This is not a YAML parser and must not be mistaken for one. Anything it
 * cannot confidently rewrite — an anchor, an alias, a merge key, a block
 * scalar, a flow collection, a quoted string with escapes in it — is sealed as
 * an opaque region: recorded, never edited, and reported to the form so that
 * one field renders locked while its neighbours stay editable. Sealing is a
 * property of a VALUE and is never inherited by its siblings, which is what
 * keeps a single anchor in a long file from costing the whole form.
 *
 * Separate from stacks.js on purpose. That file is one large IIFE where a
 * single typo silently kills every behaviour on the page; this is the highest-
 * churn code in the plugin, and keeping it outside that blast radius means a
 * bad edit here costs the editor and leaves the table, menus and stats working.
 * It is also the only way to reach any of this from a Node test, since nothing
 * inside that IIFE is reachable from outside it.
 */

(function () {
  'use strict';

  /* =====================================================================
   * Line classification
   * ===================================================================== */

  // A key, in the three spellings compose files actually use. The key itself
  // may not contain a colon, so the match stops at the first one and
  // everything after it is the value — which is how a value like
  // "https://example.org/x" survives having colons of its own.
  var KEY_RE = /^(?:"((?:[^"\\]|\\.)*)"|'((?:[^']|'')*)'|([^:#\s][^:]*?))[ \t]*:(?:[ \t]+(.*)|[ \t]*)$/;

  // Openers that mean something other than "a plain scalar starts here".
  var SPECIAL_START = /^[&*!\[\]{}?@`%]/;

  function classify(line, at) {
    var indent = 0;
    while (indent < line.length && line.charAt(indent) === ' ') indent++;

    var rest = line.slice(indent);
    var out = { line: at, indent: indent, kind: 'other' };

    // A '\r' left by a CRLF file makes an otherwise blank line non-empty. It
    // stays in the text — normalising line endings is the server's job — so
    // trim before deciding.
    if (rest.replace(/[\s﻿]+/g, '') === '') { out.kind = 'blank'; return out; }
    if (rest.charAt(0) === '#') { out.kind = 'comment'; return out; }

    if (rest.charAt(0) === '-' && (rest.length === 1 || rest.charAt(1) === ' ')) {
      out.kind = 'seq';
      var c = indent + 1;
      while (c < line.length && line.charAt(c) === ' ') c++;
      out.contentCol = c;
      // The content of a '- ' line is classified in its own right, so
      // "- target: 15108" is understood as a mapping that happens to start
      // beside the dash.
      out.sub = c < line.length ? classifyAt(line, at, c) : null;
      return out;
    }

    var m = KEY_RE.exec(rest);
    if (m && !(m[3] !== undefined && SPECIAL_START.test(m[3]))) {
      out.kind = 'key';
      out.keyRaw = m[1] !== undefined ? '"' + m[1] + '"'
                 : m[2] !== undefined ? "'" + m[2] + "'"
                 : m[3];
      out.key = m[1] !== undefined ? m[1]
              : m[2] !== undefined ? m[2].replace(/''/g, "'")
              : m[3];
      // Where the value starts, if there is one on this line.
      var after = indent + out.keyRaw.length;
      while (after < line.length && line.charAt(after) !== ':') after++;
      after++;                                                  // past the colon
      while (after < line.length && (line.charAt(after) === ' ' || line.charAt(after) === '\t')) after++;
      // A '#' where the value would start is a comment, so the key has no
      // value and opens a nested block instead. Reading "db:  # the database"
      // as a key *with* a value silently swallowed every line indented under
      // it — the service parsed away to nothing and a rename could not see
      // the references inside it.
      var hasValue = m[4] !== undefined && m[4] !== '' && m[4].charAt(0) !== '#';
      out.valueCol = hasValue ? after : -1;
      return out;
    }

    return out;
  }

  // Classify the tail of a line as though `col` were its start, keeping the
  // real line number and real column offsets.
  function classifyAt(line, at, col) {
    var sub = classify(line.slice(col), at);
    if (sub.valueCol !== undefined && sub.valueCol >= 0) sub.valueCol += col;
    if (sub.contentCol !== undefined) sub.contentCol += col;
    sub.indent = col;
    return sub;
  }

  /* =====================================================================
   * Scalars
   * ===================================================================== */

  // Splits a plain scalar from the comment that may follow it. A '#' only
  // starts a comment when a space precedes it, which is what lets a value like
  // "colour#3" stay whole.
  function splitComment(text) {
    var at = -1;
    for (var i = 1; i < text.length; i++) {
      if (text.charAt(i) === '#' && (text.charAt(i - 1) === ' ' || text.charAt(i - 1) === '\t')) { at = i; break; }
    }
    if (at < 0) return { value: text, comment: '' };
    var body = text.slice(0, at);
    var keep = body.replace(/[ \t]+$/, '');
    return { value: keep, comment: text.slice(keep.length) };
  }

  function decodeQuoted(raw) {
    if (raw.charAt(0) === '"') return raw.slice(1, -1).replace(/\\(.)/g, '$1');
    if (raw.charAt(0) === "'") return raw.slice(1, -1).replace(/''/g, "'");
    return raw;
  }

  // Would this text mean something other than itself if written unquoted?
  //
  // Deliberately narrow. Quoting something that did not need it is not a
  // harmless tidy-up: it turns 128mb into '128mb' and a PEM header into a
  // quoted string, and either way the diff shows a line the user never
  // touched. So only the cases that genuinely change meaning are listed.
  function needsQuoting(v) {
    if (v === '') return true;
    if (/^\s|\s$/.test(v)) return true;
    // '-' and '?' only open something when a space follows. Inside a word —
    // -----BEGIN, well-known, 3-4 — they are ordinary text.
    if (/^[-?:](\s|$)/.test(v)) return true;
    if (/^[,\[\]{}#&*!|>'"%@`]/.test(v)) return true;
    // A colon at the END of a scalar is a key indicator just as much as one
    // followed by a space: "8080:" written plainly is a mapping, not the text
    // "8080:". Without the $ here, clearing a port's container box wrote a
    // mapping into the ports list, the entry stopped being a port at all, and
    // its row vanished from the form while the line stayed in the file.
    if (/:(\s|$)/.test(v) || /\s#/.test(v)) return true;
    // A number written plainly is read as a number, which is what someone
    // typing a number into a number field means. Only the words that read as
    // something other than themselves are forced into quotes.
    if (/^(true|false|yes|no|on|off|null|~)$/i.test(v)) return true;
    return false;
  }

  // Renders a value back into source text.
  //
  // The rule that matters most here is that quoting is never REMOVED. A file
  // saying PUID: "99" means the ninety-nine to be a string; rewriting it as
  // PUID: 98 hands compose a number instead and changes the file's meaning
  // while looking like a harmless tidy-up.
  //
  // Returns null when the value cannot be written in a form this parser could
  // read back. Refusing beats writing something we would then have to seal.
  function emitScalar(value, style, asKey) {
    value = String(value);

    // Every form here writes one line, so a value carrying a line break has no
    // representation among them — written anyway it splits into a line the
    // parser would read as something else entirely. This is the refusal the
    // contract above promises; every caller already handles it by leaving the
    // file alone and saying so.
    if (/[\r\n]/.test(value)) return null;

    // Single-quoted YAML has no escape sequences at all, so a backslash survives
    // literally. Double-quoted does, and an unescaped \ either makes the file
    // unreadable (\d) or silently changes the value (\b, \t).
    if (value.indexOf('\\') >= 0) return "'" + value.replace(/'/g, "''") + "'";

    var hasD = value.indexOf('"') >= 0;
    var hasS = value.indexOf("'") >= 0;

    // A value holding both is still safely written single-quoted: YAML's
    // single-quote form needs no escaping for a literal '"', and the '' below
    // escapes any literal "'" the same as it always does. A stashed section's
    // JSON — which always has "s from its own keys, and often has 's from a
    // hand-written comment or command — is exactly this case.
    if (hasD) return "'" + value.replace(/'/g, "''") + "'";
    // Asked for only where the caller knows the value is a real boolean (see
    // setPart) — never inferred from the text, which is exactly what
    // needsQuoting() is right to refuse to do.
    if (style === 'bare') return value;
    if (style === 'single') return "'" + value.replace(/'/g, "''") + "'";
    if (style === 'double') return '"' + value + '"';
    // A key is read only as far as its first colon, so a colon inside one has
    // to be quoted even though the same text is perfectly safe as a value.
    // A number-shaped key (8075) is read as a number, which compose refuses
    // as a key; a value of the same shape is left plain on purpose.
    if (needsQuoting(value) || (asKey && (value.indexOf(':') >= 0 || /^[-+]?(\.?\d|\.(inf|nan)$)/i.test(value)))) {
      return hasS ? '"' + value + '"' : "'" + value.replace(/'/g, "''") + "'";
    }
    return value;
  }

  /* =====================================================================
   * The parser
   * ===================================================================== */

  function seal(ctx, start, end, reason) {
    var node = {
      kind: 'opaque',
      start: start,
      end: end,
      reason: reason,
      raw: ctx.lines.slice(start, end).join('\n')
    };
    ctx.sealed.push({ start: start, end: end, reason: reason });
    return node;
  }

  // How far a construct we are not going to touch reaches: this line, plus
  // every following line that is blank or indented deeper than its owner.
  // Trailing blanks are excluded, because a blank line separates siblings and
  // belongs to neither.
  function blockEnd(ctx, from, ownerIndent) {
    var last = from, i = from + 1;
    while (i < ctx.lines.length) {
      var c = ctx.cls[i];
      if (c.kind === 'blank') { i++; continue; }
      if (c.indent <= ownerIndent) break;
      last = i;
      i++;
    }
    return last + 1;
  }

  // Reads one value that begins at `col` on line `at`.
  // Where a quoted scalar opening at text.charAt(from) closes on this line,
  // or -1 if it does not. Inside double quotes a backslash skips the next
  // character; inside single quotes '' is an escaped quote. The parser, the
  // highlighter and the entry scanner all read a quote by this one rule.
  function quotedEnd(text, from) {
    var i;
    if (text.charAt(from) === '"') {
      for (i = from + 1; i < text.length; i++) {
        if (text.charAt(i) === '\\') { i++; continue; }
        if (text.charAt(i) === '"') return i;
      }
      return -1;
    }
    for (i = from + 1; i < text.length; i++) {
      if (text.charAt(i) === "'") {
        if (text.charAt(i + 1) === "'") { i++; continue; }
        return i;
      }
    }
    return -1;
  }

  function scanValue(ctx, at, col, ownerIndent, ownerKey) {
    var line = ctx.lines[at];
    var rest = line.slice(col);
    var head = rest.charAt(0);

    if (ownerKey === '<<') return seal(ctx, at, blockEnd(ctx, at, ownerIndent), 'merge');
    if (head === '|' || head === '>') return seal(ctx, at, blockEnd(ctx, at, ownerIndent), 'block-scalar');
    if (head === '&') return seal(ctx, at, blockEnd(ctx, at, ownerIndent), 'anchor');
    if (head === '*') return seal(ctx, at, blockEnd(ctx, at, ownerIndent), 'alias');
    if (head === '!') return seal(ctx, at, blockEnd(ctx, at, ownerIndent), 'tag');
    if (head === '[' || head === '{') return seal(ctx, at, blockEnd(ctx, at, ownerIndent), 'flow');

    if (head === '"' || head === "'") {
      var end = quotedEnd(rest, 0);
      if (end < 0) return seal(ctx, at, blockEnd(ctx, at, ownerIndent), 'multiline-scalar');

      var raw = rest.slice(0, end + 1);
      // An escape table is long and getting one entry wrong corrupts a value
      // silently, so a double-quoted string carrying any backslash is left
      // alone rather than half-understood.
      if (head === '"' && raw.indexOf('\\') >= 0) {
        return seal(ctx, at, at + 1, 'escape');
      }

      var tail = rest.slice(end + 1);
      if (tail.replace(/^[ \t]+/, '').charAt(0) !== '#' && tail.trim() !== '') {
        return seal(ctx, at, at + 1, 'unparsable');
      }

      return {
        kind: 'scalar', start: at, end: at + 1, line: at, col: col,
        raw: raw, value: decodeQuoted(raw),
        style: head === '"' ? 'double' : 'single',
        comment: tail, commentCol: col + end + 1
      };
    }

    var split = splitComment(rest);
    return {
      kind: 'scalar', start: at, end: at + 1, line: at, col: col,
      raw: split.value, value: split.value, style: 'plain',
      comment: split.comment, commentCol: col + split.value.length
    };
  }

  function significant(ctx, i) {
    while (i < ctx.lines.length && (ctx.cls[i].kind === 'blank' || ctx.cls[i].kind === 'comment')) i++;
    return i;
  }

  // The first line of the run of comments sitting directly above `at`. A blank
  // line stops the walk: a comment separated from a key by a blank line is
  // commenting on the section, not on that key, and must not be dragged along
  // when the key is removed.
  function leadOf(ctx, at, indent) {
    var i = at - 1;
    while (i >= 0 && ctx.cls[i].kind === 'comment' && ctx.cls[i].indent >= indent) i--;
    return i + 1;
  }

  // The key-shaped view of line `i` at column `col`, or null. A sequence item
  // may carry its first key beside the dash, which is the second case here.
  function keyAt(ctx, i, col, allowSub) {
    var c = ctx.cls[i];
    if (c.kind === 'key' && c.indent === col) return c;
    if (allowSub && c.kind === 'seq' && c.contentCol === col && c.sub && c.sub.kind === 'key') return c.sub;
    return null;
  }

  function parsePair(ctx, at, indent, k) {
    var pair = {
      kind: 'pair', key: k.key, keyRaw: k.keyRaw, indent: indent,
      start: at, end: at + 1, leadStart: leadOf(ctx, at, indent),
      value: null, comment: ''
    };

    if (k.valueCol >= 0) {
      pair.value = scanValue(ctx, at, k.valueCol, indent, k.key);
      pair.end = pair.value.end;
      if (pair.value.kind === 'scalar') pair.comment = pair.value.comment;
      return { node: pair, next: pair.end };
    }

    // Nothing after the colon, so the value is whatever follows.
    var j = significant(ctx, at + 1);
    if (j < ctx.lines.length) {
      var c = ctx.cls[j];
      // A sequence may sit at its key's own indent as well as deeper. Both are
      // legal, both appear in real files, and only the deeper one is obvious.
      if (c.kind === 'seq' && c.indent >= indent) {
        var s = parseSeq(ctx, j, c.indent);
        pair.value = s.node; pair.end = s.node.end;
        return { node: pair, next: s.next };
      }
      if (c.kind === 'key' && c.indent > indent) {
        var m = parseMap(ctx, j, c.indent, false);
        pair.value = m.node; pair.end = m.node.end;
        return { node: pair, next: m.next };
      }
      if (c.indent > indent) {
        // Something deeper that is neither a key nor an item.
        var to = blockEnd(ctx, at, indent);
        pair.value = seal(ctx, at + 1, to, 'unparsable');
        pair.end = to;
        return { node: pair, next: to };
      }
    }
    return { node: pair, next: at + 1 };     // a key with nothing under it
  }

  function parseMap(ctx, at, indent, allowSub) {
    var map = { kind: 'map', indent: indent, start: at, end: at + 1, keys: [], pairs: {} };
    var i = at, first = true;

    while (i < ctx.lines.length) {
      var j = significant(ctx, i);
      if (j >= ctx.lines.length) break;

      // No separate indent guard. keyAt already insists on the exact column,
      // and a guard on cls[j].indent would reject the first line of a mapping
      // that starts beside a dash — where the line's own indent is the dash's,
      // not the key's.
      var k = keyAt(ctx, j, indent, first && allowSub);
      if (!k) break;

      var p = parsePair(ctx, j, indent, k);
      if (map.pairs[p.node.key] === undefined) {
        map.keys.push(p.node.key);
        map.pairs[p.node.key] = p.node;
      } else {
        ctx.warnings.push({
          line: j,
          message: 'The key "' + p.node.key + '" appears more than once here. The first one is used.'
        });
      }
      map.end = p.node.end;
      // Never go backwards, and never stand still. This costs one comparison
      // and rules out a hung browser tab, which is the one failure mode of a
      // hand-written parser that a user cannot recover from.
      i = p.next > j ? p.next : j + 1;
      first = false;
    }
    return { node: map, next: i };
  }

  function parseItem(ctx, at, indent) {
    var c = ctx.cls[at];
    var item = {
      kind: 'item', indent: indent, contentCol: c.contentCol,
      start: at, end: at + 1, leadStart: leadOf(ctx, at, indent),
      value: null, comment: ''
    };

    if (!c.sub) {                       // a bare '-' with nothing after it
      item.value = null;
      return { node: item, next: at + 1 };
    }

    if (c.sub.kind === 'key') {
      var m = parseMap(ctx, at, c.contentCol, true);
      item.value = m.node; item.end = m.node.end;
      return { node: item, next: m.next };
    }

    item.value = scanValue(ctx, at, c.contentCol, indent, null);
    item.end = item.value.end;
    if (item.value.kind === 'scalar') item.comment = item.value.comment;
    return { node: item, next: item.end };
  }

  function parseSeq(ctx, at, indent) {
    var seq = { kind: 'seq', indent: indent, start: at, end: at + 1, items: [] };
    var i = at;

    while (i < ctx.lines.length) {
      var j = significant(ctx, i);
      if (j >= ctx.lines.length) break;
      var c = ctx.cls[j];
      if (c.kind !== 'seq' || c.indent !== indent) break;

      var it = parseItem(ctx, j, indent);
      seq.items.push(it.node);
      seq.end = it.node.end;
      i = it.next > j ? it.next : j + 1;      // same progress guard as parseMap
    }
    return { node: seq, next: i };
  }

  function parse(text) {
    text = String(text == null ? '' : text);

    var bom = '';
    if (text.charAt(0) === '﻿') { bom = '﻿'; text = text.slice(1); }

    // A '\r' left in a line stops KEY_RE matching "key:\r" and seals the whole
    // document as unparsable, though `docker compose up` reads it perfectly.
    // Stripped here and restored in serialise(). Any CRLF at all marks the
    // whole file CRLF, so a file with mixed endings comes out consistent
    // rather than half-converted. Note that lineStart below counts one
    // character per break, so an offset handed in from elsewhere has to be
    // one into the stripped text — which is what a textarea gives, since the
    // browser normalises its value the same way.
    var eol = text.indexOf('\r\n') >= 0 ? '\r\n' : '\n';
    if (eol === '\r\n') text = text.replace(/\r\n/g, '\n');

    var lines = text.split('\n');
    var starts = [], off = bom.length, i;
    for (i = 0; i < lines.length; i++) { starts.push(off); off += lines[i].length + 1; }

    var doc = {
      kind: 'doc', bom: bom, eol: eol, lines: lines, lineStart: starts,
      root: null, sealed: [], warnings: []
    };

    var ctx = { lines: lines, cls: [], sealed: doc.sealed, warnings: doc.warnings };
    for (i = 0; i < lines.length; i++) ctx.cls.push(classify(lines[i], i));

    // Three things seal the whole file rather than one value, because each of
    // them changes what every other line in it means.
    var whole = '';
    for (i = 0; i < lines.length && !whole; i++) {
      var lead = /^[ \t]*/.exec(lines[i])[0];
      if (lead.indexOf('\t') >= 0) whole = 'tab-indent';
      else if (/^%(YAML|TAG)\b/.test(lines[i])) whole = 'directive';
    }
    if (!whole) {
      var seenReal = false;
      for (i = 0; i < lines.length; i++) {
        var k = ctx.cls[i];
        if (k.kind === 'blank' || k.kind === 'comment') continue;
        if (/^(---|\.\.\.)\s*$/.test(lines[i])) {
          if (seenReal) {
            // A marker after real content only starts a second document if
            // more real content actually follows it. A lone trailing '...'
            // that just closes the file, with nothing but blanks/comments
            // (or further markers) after it, is one document.
            var after = i + 1;
            while (after < lines.length) {
              var ak = ctx.cls[after];
              if (ak.kind === 'blank' || ak.kind === 'comment') { after++; continue; }
              if (/^(---|\.\.\.)\s*$/.test(lines[after])) { after++; continue; }
              break;
            }
            if (after < lines.length) { whole = 'multi-doc'; break; }
            continue;
          }
          continue;                                   // a leading --- is fine
        }
        seenReal = true;
      }
    }
    if (whole) {
      doc.root = seal(ctx, 0, lines.length, whole);
      return doc;
    }

    var j = significant(ctx, 0);
    // A lone document marker at the top (or a leading '...') doesn't decide
    // the root kind itself — skip it exactly as a leading comment already is,
    // and look at what follows. doc.lines is untouched either way, so every
    // offset the parser records stays line-based and serialise() reproduces
    // the marker verbatim; skipping it here only changes where root parsing
    // starts, not what gets written back. A loop rather than one skip because
    // the scan above accepts any run of markers before the first real line,
    // and one that stopped after a single marker would seal a file that scan
    // had just called fine.
    while (j < lines.length && /^(---|\.\.\.)\s*$/.test(lines[j])) {
      j = significant(ctx, j + 1);
    }
    if (j >= lines.length) {
      doc.root = { kind: 'map', indent: 0, start: 0, end: 0, keys: [], pairs: {} };
      return doc;
    }
    if (ctx.cls[j].kind !== 'key') {
      doc.root = seal(ctx, j, lines.length, 'unparsable');
      return doc;
    }
    var rootParse = parseMap(ctx, j, ctx.cls[j].indent, false);
    doc.root = rootParse.node;

    // parseMap breaks silently at the first line it cannot make sense of, by
    // design — see the comment above it — so nothing says the parse stopped
    // short of the file's end unless this checks for it. significant() is the
    // same "ignore a trailing blank or comment" walk parseMap itself already
    // uses, so a file that merely ends in a comment is not flagged as cut off.
    // A trailing '...' or '---' is exactly as harmless here as it was for the
    // leading-marker skip above (doc.lines is never touched either way) — so
    // it is skipped the same way, alternating with significant() in case a
    // blank or comment line sits between two markers.
    var tail = significant(ctx, rootParse.next);
    while (tail < lines.length && /^(---|\.\.\.)\s*$/.test(lines[tail])) {
      tail = significant(ctx, tail + 1);
    }
    if (tail < lines.length) {
      seal(ctx, rootParse.next, lines.length, 'unparsable');
      ctx.warnings.push({
        line: tail,
        message: 'Line ' + (tail + 1) + ' could not be read, so the rest of the file is being left ' +
                 'alone. This is usually caused by a line indented differently from the ones around it.'
      });
      doc.unreadTail = true;
      // Which line, alongside the flag. Anything that refuses because of an
      // unread tail can then say where it is rather than telling the person
      // to go and look for it — the warning above already knows, and only
      // the editor was showing it.
      doc.unreadLine = tail;
    }
    return doc;
  }

  function serialise(doc) {
    return doc.bom + doc.lines.join(doc.eol || '\n');
  }

  /* =====================================================================
   * Editing
   * ===================================================================== */

  // Every mutation goes through here, and every mutation ends in a full
  // re-parse. Files are a few hundred lines and the parser is a handful of
  // single forward walks, so it costs nothing measurable — and it removes the
  // entire class of bug where an insertion shifts the lines below it and every
  // range recorded against them silently goes stale.
  //
  // The price is one rule callers must keep: never hold a node across an edit.
  // The form holds field ids, which are derived from the binder and the
  // container-side target, and so survive a re-parse unchanged.
  // How many entries splice() keeps of what it did. Diagnosis only needs the
  // most recent handful of structural writes; an editing session can run for
  // hours, so the journal is capped rather than left to grow with it.
  var SPLICE_JOURNAL_MAX = 50;

  function splice(doc, at, remove, insert) {
    var args = [at, remove].concat(insert || []);
    Array.prototype.splice.apply(doc.lines, args);
    // Not a check — just a record of what the operation actually did, kept
    // for diagnosis (PLAN_66 §4). An index, a count removed and the lines
    // inserted, no more: nothing here is compared against anything yet.
    (doc.spliceLog = doc.spliceLog || []).push({ at: at, removed: remove, inserted: (insert || []).length });
    if (doc.spliceLog.length > SPLICE_JOURNAL_MAX) doc.spliceLog.shift();
    // Re-parsed joined with plain '\n' — the lines hold no carriage returns
    // after parse() strips them, so this never touches doc.eol; only lines,
    // lineStart, root, sealed and warnings are copied back below.
    var next = parse(doc.bom + doc.lines.join('\n'));
    doc.lines = next.lines;
    doc.lineStart = next.lineStart;
    doc.root = next.root;
    doc.sealed = next.sealed;
    doc.warnings = next.warnings;
    doc.unreadTail = next.unreadTail;
    doc.unreadLine = next.unreadLine;
    return doc;
  }

  // A write that inserts or removes structure has to refuse once any part of
  // the file failed to parse — the unread region could hold anything,
  // including the very key the write is about to add a second copy of. An
  // in-place edit on a line the parser did read is unaffected; see PLAN_60a.
  function hasUnreadTail(doc) {
    return !!(doc && doc.unreadTail);
  }

  // True once the text at a spot's line/col/len no longer matches the text
  // the spot was built from — the exact way PLAN_64 Phase B's bug happened:
  // declaring a network re-parsed the document, which shifted every service
  // line up by one, and the write that followed used the old line number and
  // landed mid-word. `spot.text` is missing only for a spot with nothing to
  // compare (a zero-width insertion point) or one built before this guard
  // existed; either way there is nothing to catch it against, so it passes.
  function spotStale(doc, spot) {
    if (!spot || spot.text === undefined) return false;
    var line = doc.lines[spot.line];
    var stale = line === undefined ||
                line.slice(spot.col, spot.col + spot.len) !== spot.text;
    // Recorded on the document, because every writer here reports failure as a
    // bare false and the caller cannot otherwise tell "this value will not fit
    // in a compose file" from "the position went stale". Those two need
    // OPPOSITE advice — the first says edit it by hand, the second says try
    // again — so a caller that cannot tell them apart has to give one of them
    // wrong. Cleared on every check so it never describes an older failure.
    doc.staleWrite = stale;
    return stale;
  }

  // Replaces one scalar in place. Everything after it on the line — the run of
  // spaces and any comment — rides along in the tail slice untouched, which is
  // why keeping comments through an edit needs no code of its own.
  function writeScalar(doc, where, decoded, style) {
    var raw = emitScalar(decoded, style, where.isKey);
    if (raw === null) return false;
    // Precondition, not postcondition: fail before doc.lines is touched, so
    // there is nothing to revert. See spotStale() and PLAN_66.
    if (spotStale(doc, where)) return false;

    var line = doc.lines[where.line];
    doc.lines[where.line] = line.slice(0, where.col) + raw + line.slice(where.col + where.len);
    splice(doc, 0, 0, []);                    // re-parse, no line count change
    return true;
  }

  /* =====================================================================
   * Binding the file to form fields
   * ===================================================================== */

  // The whole vocabulary the form knows, one entry per compose key: what
  // shape its value takes, what to call it, which declared-name namespace
  // (see buildForm's `declared`) a list entry's value is a reference into.
  // Everything harvest(), inferTitle() and inferType() need is read from
  // here, so adding a key is one line instead of edits in four places.
  var KEYS = {
    image:          { shape: 'scalar', always: 1 },
    container_name: { shape: 'scalar', always: 1 },
    restart:        { shape: 'scalar', always: 1 },
    // No `always: 1` — PLAN_34 phase 4 took network_mode out of the form
    // deliberately (Adrian's own files never use it). A file that already
    // sets one still reads as an ordinary editable Advanced row, in file
    // order, same as any other key with no control of its own.
    network_mode:   { shape: 'scalar' },

    ports:          { shape: 'list',  entry: 'port'   },
    volumes:        { shape: 'list',  entry: 'volume', from: 'volumes' },
    devices:        { shape: 'list',  entry: 'device' },
    environment:    { shape: 'pairs' },
    labels:         { shape: 'pairs' },

    networks:       { shape: 'list',  entry: 'plain', from: 'networks' },
    secrets:        { shape: 'list',  entry: 'plain', from: 'secrets'  },
    configs:        { shape: 'list',  entry: 'plain', from: 'configs'  },
    depends_on:     { shape: 'list',  entry: 'plain', from: 'services', title: 'Starts after' },
    profiles:       { shape: 'list',  entry: 'plain' },
    dns:            { shape: 'list',  entry: 'plain', title: 'DNS servers' },
    cap_add:        { shape: 'list',  entry: 'plain', title: 'Extra permissions' },
    cap_drop:       { shape: 'list',  entry: 'plain', title: 'Dropped permissions' },
    expose:         { shape: 'list',  entry: 'plain', title: 'Internal ports', type: 'port' },
    env_file:       { shape: 'list',  entry: 'plain', title: 'Variable files', tool: 'browse' },

    healthcheck:    { shape: 'block', title: 'Health check' },
    deploy:         { shape: 'block', title: 'Resource limits' },
    logging:        { shape: 'block', title: 'Logging' },
    // No `always: 1` — unlike the Container group's three keys, an absent
    // build: is not offered as a blank block on every service, only shown
    // when the file already has one.
    build:          { shape: 'block', title: 'Build' },

    command:        { shape: 'scalar' },
    entrypoint:     { shape: 'scalar' },
    user:           { shape: 'scalar' },
    hostname:       { shape: 'scalar' },
    privileged:     { shape: 'scalar', type: 'boolean' },
    shm_size:       { shape: 'scalar' },
    working_dir:    { shape: 'scalar', title: 'Working folder' },
    mem_limit:      { shape: 'scalar', title: 'Memory limit' },
    pull_policy:    { shape: 'scalar', title: 'When to pull the image' },
    stop_signal:    { shape: 'scalar', title: 'Stop signal' },
    ipc:            { shape: 'scalar', title: 'IPC mode' },
    pid:            { shape: 'scalar', title: 'Process namespace' },
    read_only:      { shape: 'scalar', type: 'boolean', title: 'Read-only filesystem' },
    init:           { shape: 'scalar', type: 'boolean' },
    tty:            { shape: 'scalar', type: 'boolean' },
    stdin_open:     { shape: 'scalar', type: 'boolean', title: 'Keep input open' },
    // Explicit type, no title, for these two and none of the other ~49
    // uncovered keys: an unknown key's type is guessed from its value, which
    // works for true/false and fails for yes/no — the explicit type is also
    // what stops the value being written back quoted. The title comes from
    // DESCRIPTIONS via inferTitle() now, so giving one here would be a
    // second source of truth for the same words.
    oom_kill_disable: { shape: 'scalar', type: 'boolean' },
    attach:           { shape: 'scalar', type: 'boolean' }
  };

  // TOP_SPEC_KEYS / SERVICE_SPEC_KEYS — the valid keys the COMPOSE
  // SPECIFICATION itself accepts, at the top level and inside one service.
  // This is NOT the same list as KEYS above, and merging them would be a
  // bug: KEYS is the ~40 service keys the FORM currently draws a control
  // for, whereas compose accepts around 90. A real, valid setting the form
  // has no control for yet — sysctls, extra_hosts, ulimits — must never be
  // flagged as a typo just because KEYS does not mention it. KEYS grows
  // only when a new control is built; these two grow only when the compose
  // specification itself gains a key. Used only by lint() below.
  var TOP_SPEC_KEYS = ['services', 'networks', 'volumes', 'configs', 'secrets', 'name', 'include', 'version'];

  var SERVICE_SPEC_KEYS = [
    'annotations', 'attach', 'blkio_config', 'build', 'cap_add', 'cap_drop', 'cgroup',
    'cgroup_parent', 'command', 'configs', 'container_name', 'cpu_count', 'cpu_percent',
    'cpu_period', 'cpu_quota', 'cpu_rt_period', 'cpu_rt_runtime', 'cpu_shares', 'cpus', 'cpuset',
    'credential_spec', 'depends_on', 'deploy', 'develop', 'device_cgroup_rules', 'devices', 'dns',
    'dns_opt', 'dns_search', 'domainname', 'entrypoint', 'env_file', 'environment', 'expose',
    'extends', 'external_links', 'extra_hosts', 'gpus', 'group_add', 'healthcheck', 'hostname',
    'image', 'init', 'ipc', 'isolation', 'label_file', 'labels', 'links', 'logging', 'mac_address',
    'mem_limit', 'mem_reservation', 'mem_swappiness', 'memswap_limit', 'network_mode', 'networks',
    'oom_kill_disable', 'oom_score_adj', 'pid', 'pids_limit', 'platform', 'ports', 'post_start',
    'pre_stop', 'privileged', 'profiles', 'provider', 'pull_policy', 'pull_refresh_after',
    'read_only', 'restart', 'runtime', 'scale', 'secrets', 'security_opt', 'shm_size', 'stdin_open',
    'stop_grace_period', 'stop_signal', 'storage_opt', 'sysctls', 'tmpfs', 'tty', 'ulimits', 'user',
    'userns_mode', 'uts', 'volumes', 'volumes_from', 'working_dir'
  ];

  function specSetOf(list) {
    var out = {};
    for (var i = 0; i < list.length; i++) out[list[i]] = true;
    return out;
  }
  var TOP_SPEC_SET = specSetOf(TOP_SPEC_KEYS);
  var SERVICE_SPEC_SET = specSetOf(SERVICE_SPEC_KEYS);

  // PLAN_67 step 1: the house order tidy() lays a service's own keys into.
  // This is the order the form already renders its groups in — stacks.js's
  // GROUPS table — so the file and the form teach the same shape. tests/
  // tidy.js checks the two tables agree, so a group added to one and
  // forgotten in the other is caught rather than silently drifting apart.
  // `<<` and `x-unraid` are not listed: tidy() pins the merge key first and
  // x-unraid last in every service regardless of this table, because both
  // would otherwise sort in the wrong place by accident of spelling. Any
  // service key not named here (a real compose key the form has no control
  // for yet, or a typo) keeps its existing relative order, placed after the
  // known keys and before x-unraid.
  var SERVICE_ORDER = [
    'image', 'container_name', 'restart', 'network_mode', 'networks', 'ports',
    'volumes', 'environment', 'devices', 'labels', 'healthcheck', 'deploy',
    'build', 'depends_on', 'secrets', 'configs', 'profiles', 'dns', 'cap_add',
    'cap_drop', 'expose', 'env_file', 'logging'
  ];

  // PLAN_67 step 2: the house order for the file's own TOP-LEVEL keys —
  // a different table from SERVICE_ORDER above, and a different rule for
  // where x-unraid sits. Inside a service x-unraid is StaXX's own tail of
  // settings and is pinned LAST; at the top level it is metadata about the
  // whole file, sits with the other two housekeeping keys, and is pinned
  // nowhere here because its place — third, above services: — is simply
  // written into this list, matching what the converter already emits.
  // Any top-level key not named here keeps its own relative order, placed
  // after the known ones (there is no "before x-unraid" pin to place it
  // ahead of, unlike a service's tail).
  var TOP_ORDER = [
    'name', 'include', 'x-unraid', 'services', 'networks', 'volumes',
    'configs', 'secrets'
  ];

  // Nested values the form can edit. The parser reaches these already and
  // writeScalar needs only a spot — the only thing missing was a field pointing
  // at one. An ABSENT leaf is never offered: creating a healthcheck block means
  // inserting nested keys, which nothing here can do (see PLAN_7.md).
  var LEAVES = {
    healthcheck: {
      test:           'The check itself',
      interval:       'Check every',
      timeout:        'Give up after',
      retries:        'Failures allowed',
      start_period:   'Grace period at start',
      start_interval: 'Checking every, while starting',
      disable:        'Disabled'
    },
    deploy: {
      'resources.limits.cpus':         'CPU limit',
      'resources.limits.memory':       'Memory limit',
      'resources.reservations.cpus':   'CPU reserved',
      'resources.reservations.memory': 'Memory reserved'
    },
    // options is a free-form map with no fixed shape, so it is left to the
    // Advanced catch-all rather than offered a leaf here.
    logging: {
      driver: 'Log driver'
    },

    // The everyday build: scalars only — BUILD_LEAVES (below) lists all 20
    // of build:'s own keys, but harvestLeaves() offers every LEAVES path on
    // every service whether or not the file has it, so a long list here would
    // be 17 empty boxes nobody asked for (PLAN_21 section 2). Anything else
    // written under build: (args, cache_from, ssh...) still gets its own row
    // from harvestBlock's uncovered-children pass, so nothing goes missing.
    build: {
      context:    'Build context',
      dockerfile: 'Dockerfile path',
      target:     'Build stage'
    }
  };

  // Measured on compose 2.40.3 outside a swarm: these five are parsed and then
  // ignored, while resources, replicas and restart_policy are honoured. A box
  // that looks like it works and does nothing is the failure this form exists
  // to avoid. Keyed by full target name so it cannot collide with another
  // block's child.
  var SWARM_ONLY = { 'deploy.placement': 1, 'deploy.update_config': 1,
                     'deploy.rollback_config': 1, 'deploy.endpoint_mode': 1, 'deploy.mode': 1 };

  // A declaration's settings the form knows what to do with — the same shape
  // as LEAVES above, pointed at harvestBlock via a table argument rather than
  // a second copy of the walk. DECL_PRIMARY is the one setting per kind that
  // stands for the whole declaration and gets its own box on the row, so it
  // is excluded from the fold rather than shown twice.
  var DECL_LEAVES = {
    networks: { driver: 'Driver', internal: 'Internal only, no outside access',
                external: 'Created outside this file', name: 'Real name in Docker',
                attachable: 'Attachable', ipam: 'IP address management' },
    volumes:  { driver: 'Driver', external: 'Created outside this file',
                name: 'Real name in Docker' },
    secrets:  { file: 'File on the server', environment: 'From a variable',
                external: 'Created outside this file' },
    configs:  { file: 'File on the server', external: 'Created outside this file' }
  };
  var DECL_PRIMARY = { networks: 'driver', volumes: 'driver', secrets: 'file', configs: 'file' };

  // A leading space is never a legal driver name, so this can never collide
  // with one the file actually names — the same guard VOL_FOLDER_SENTINEL
  // uses in stacks.js for the volume host box.
  var EXTERNAL_CHOICE = ' external';

  // networks and volumes only: their row box is a driver dropdown, and driver
  // and external are two answers to the same question. A secret's or config's
  // row box is a file path, so the same merge there would cost more than it
  // saves — they keep external as an ordinary folded leaf.
  var DECL_EXTERNAL_ROW = { networks: 1, volumes: 1 };

  // depends_on's long-form entry: a dependency name (a key, harvested via
  // keySpot() below — see collectServiceRefs(), which follows a rename the
  // same way) plus condition on the row itself, and these two folded away
  // below it, present-or-absent the same way LEAVES treats healthcheck/deploy.
  var DEPENDS_LEAVES = {
    restart:  'Restart this service too when the dependency restarts',
    required: 'This dependency must start successfully for this service to start'
  };

  function keySpec(k) { return KEYS[k] || null; }

  // Derived once at load rather than per service. ALWAYS_KEYS must stay in
  // table order — image, container_name, restart — because the Container
  // group's field count depends on it (see harvest()); network_mode was a
  // fourth entry here until PLAN_34 phase 4 took it out of the form
  // entirely. LIST_KEY
  // maps a binder (what a harvested field calls itself) back to the compose
  // key it lives under, for addItem()/removeItem(); env/label are pairs
  // shapes so the table carries no `entry` for them and they are added by
  // hand. FROM_WORD is only for phrasing the 1e dangling-reference note.
  var ALWAYS_KEYS = [];
  var LIST_KEY = { env: 'environment', label: 'labels' };
  var FROM_WORD = { networks: 'network', volumes: 'volume', secrets: 'secret',
                     configs: 'config', services: 'service' };
  for (var _k in KEYS) {
    if (!KEYS.hasOwnProperty(_k)) continue;
    if (KEYS[_k].always) ALWAYS_KEYS.push(_k);
    if (KEYS[_k].shape === 'list' && KEYS[_k].entry !== 'plain') LIST_KEY[KEYS[_k].entry] = _k;
  }

  var LOCK_WORDS = {
    'merge':            'this comes from a shared block higher up the file',
    'anchor':           'this is a shared block other parts of the file reuse',
    'alias':            'this points at a shared block higher up the file',
    'tag':              'this carries a YAML tag',
    'block-scalar':     'this is written across several lines',
    'flow':             'this is written as a list on one line',
    'escape':           'this text contains escape characters',
    'multiline-scalar': 'this text runs over more than one line',
    'unparsable':       'this is written in a way the form cannot read',
    'tab-indent':       'this file is indented with tabs',
    'directive':        'this file uses a YAML directive',
    'multi-doc':        'this file holds more than one document'
  };

  function lockReason(code) {
    return LOCK_WORDS[code] || 'this is written in a way the form cannot read';
  }

  // Container port, normalised so that "8096", 8096 and "8096/tcp" are one
  // thing. Everything is matched on the container side; the host side is what
  // someone edits, and keying on it would break the binding on every change.
  function portKey(v) {
    var s = String(v).trim();
    var bits = s.split('/');
    var proto = (bits[1] || 'tcp').toLowerCase();
    return bits[0] + '/' + proto;
  }

  function scalarSpot(node) {
    // node.raw IS the text at [node.col, node.col + node.raw.length) on
    // node.line — that is where the parser read it from — so it doubles as
    // the "what was here" record a later write checks itself against.
    return { line: node.line, col: node.col, len: node.raw.length, style: node.style, text: node.raw };
  }

  // Where a mapping key sits on its own line. A variable's NAME is as much a
  // field as its value is — without this, adding one would produce a row that
  // could never be called anything.
  function keySpot(pair) {
    var q = pair.keyRaw.charAt(0);
    return {
      line: pair.start, col: pair.indent, len: pair.keyRaw.length,
      style: q === '"' ? 'double' : q === "'" ? 'single' : 'plain',
      isKey: true, text: pair.keyRaw
    };
  }

  // One editable box. Writing it back is spot := pre + value + post, so a part
  // can address half of a scalar that holds two things — which is exactly what
  // "8096:8097" is.
  //
  // `creatable`, when true, marks a part that has no spot yet but is still
  // meant to render as a writable box rather than a disabled one — the two
  // blank extras (fixed IPv4/hardware address) harvestNetworksMap() offers on
  // a network map entry (PLAN_34 phase 3c). It exists because boxHtml()'s own
  // dead/disabled check in stacks.js only recognises a whole FIELD as
  // creatable (f.absent, f.path) — this is one PART of an otherwise-present
  // field, so the field-level flags say nothing about it.
  function part(value, spot, pre, post, creatable) {
    return { value: value, spot: spot || null, pre: pre || '', post: post || '', creatable: !!creatable };
  }

  // A part with no line of its own to bind to — an unreadable child of a
  // long-form entry (a list such as aliases:, or a map nested two levels
  // down such as bind.options). A separate constructor rather than more
  // optional arguments on part(): every call site there passes positionally,
  // and this shape needs two fields (raw, reason) part() has no use for.
  function lockedPart(raw, reason) {
    return { value: '', spot: null, pre: '', post: '', creatable: false, locked: true, raw: raw, reason: reason };
  }

  // Split on ':' only outside a ${...}, because a variable's default value can
  // contain one — "${PORT:-8080}:80" is two fields, not three, and splitting it
  // naively hands the host box "-8081}" and destroys the expression on write.
  function splitOutsideVars(s) {
    var out = [], start = 0, depth = 0;
    for (var i = 0; i < s.length; i++) {
      if (s.charAt(i) === '$' && s.charAt(i + 1) === '{') { depth++; i++; continue; }
      if (s.charAt(i) === '}' && depth > 0) { depth--; continue; }
      if (s.charAt(i) === ':' && depth === 0) { out.push(s.slice(start, i)); start = i + 1; }
    }
    out.push(s.slice(start));
    return out;
  }

  // A short-form port: [ip:]host:container[/proto], or a bare container port.
  // Both halves live in one scalar, so each part rebuilds the whole string
  // around the half it owns.
  function splitPortShort(text, spot) {
    var proto = '', body = text;
    var slash = body.lastIndexOf('/');
    if (slash > 0 && /^[a-zA-Z]+$/.test(body.slice(slash + 1))) {
      proto = body.slice(slash);
      body  = body.slice(0, slash);
    }

    var bits = splitOutsideVars(body);
    if (bits.length === 1) {
      // Only a container port, so compose picks the host port itself. The
      // digits still have room for a protocol suffix after them even when
      // none is written yet, so proto gets a real spot rather than a dead one.
      var hostPart1 = part('', null);
      var containerPart1 = part(bits[0], spot, '', proto);
      // The value carries its own leading slash ('/udp' or '') so choosing
      // the empty option writes the separator away too — writeScalar needs
      // no special case for "no protocol chosen".
      var protoPart1 = part(proto, spot, bits[0], '');
      return {
        key: portKey(bits[0] + proto),
        host: hostPart1, container: containerPart1, proto: protoPart1,
        parts: { host: hostPart1, container: containerPart1, proto: protoPart1 },
        // Matched by its exact text in buildForm's network-kind pass, which
        // clears it on a host or macvlan service where it is untrue. Reword
        // it there too.
        hostNote: 'compose picks the host port for this one'
      };
    }

    var container = bits[bits.length - 1];
    var host      = bits[bits.length - 2];
    var lead      = bits.slice(0, bits.length - 2).join(':');
    var leadIn    = lead ? lead + ':' : '';

    var hostPart      = part(host, spot, leadIn, ':' + container + proto);
    var containerPart = part(container, spot, leadIn + host + ':', proto);
    // Same separator-carrying rule as the single-bit branch above.
    var protoPart      = part(proto, spot, leadIn + host + ':' + container, '');

    return {
      key: portKey(container + proto),
      host: hostPart, container: containerPart, proto: protoPart,
      parts: { host: hostPart, container: containerPart, proto: protoPart }
    };
  }

  // A short-form volume or device: host:container[:mode], or a single path.
  function splitPathShort(text, spot) {
    var bits = splitOutsideVars(text);
    if (bits.length === 1) {
      // An anonymous volume — docker manages the storage, so there is no host
      // path to show or change, and no mode slot either: a bare name has
      // nowhere to hang ':ro' without a host segment beside it. A null spot
      // renders the box dead rather than dropping it from the form.
      var hostPart1 = part('', null);
      var containerPart1 = part(bits[0], spot);
      var modePart1 = part('', null);
      return {
        key: bits[0],
        host: hostPart1, container: containerPart1,
        parts: { host: hostPart1, container: containerPart1, mode: modePart1 },
        hostNote: 'docker manages the storage for this one'
      };
    }

    var mode = '';
    if (bits.length > 2 && /^[a-zA-Z,]+$/.test(bits[bits.length - 1]) &&
        bits[bits.length - 1].charAt(0) !== '/') {
      mode = ':' + bits.pop();
    }
    var container = bits[bits.length - 1];
    var host      = bits.slice(0, bits.length - 1).join(':');

    var hostPart      = part(host, spot, '', ':' + container + mode);
    var containerPart = part(container, spot, host + ':', mode);
    // The mode part's value carries its own leading colon (':ro' or '') so
    // choosing the empty option writes the separator away too — writeScalar
    // needs no special case for "no mode chosen". Kept separate from the
    // `mode` string below, which stays stripped for callers that read it
    // directly (collectDeclaredRefs, and the 'ro' tag in stacks.js).
    var modePart      = part(mode, spot, host + ':' + container, '');

    return {
      key: container,
      mode: mode.slice(1),
      host: hostPart, container: containerPart,
      parts: { host: hostPart, container: containerPart, mode: modePart }
    };
  }

  // A plain list entry is one whole value, so it keys on itself. Unlike a port
  // or a mount there is no container half to bind to, which means renaming an
  // entry IS replacing it.
  //
  // An empty entry is bound like any other rather than refused. Refusing one
  // dropped its row from the form while the line stayed in the file, which
  // left it reachable only in the Compose view — an entry with no value is an
  // unfinished edit, and the way to finish or delete it is to be able to see
  // it.
  function splitPlain(text, spot) {
    var s = String(text).trim();
    return { key: s, parts: { value: part(s, spot) } };
  }

  // One editable thing found in a service.
  function target(binder, key, opts) {
    var c = opts.comment || { secret: false, required: false, note: '' };
    return {
      binder: binder,
      target: key,
      parts: opts.parts || {},
      mode: opts.mode || '',
      range: opts.range,
      note: c.note,
      secret: c.secret,
      required: c.required,
      commentSpot: opts.commentSpot || null,
      raw: opts.raw || '',
      locked: !!opts.locked,
      lockReason: opts.lockReason || '',
      absent: !!opts.absent,
      blocked: !!opts.blocked,
      advice: opts.advice || [],
      listKey: opts.listKey || '',
      // A plain list entry's position in the seq — undefined for anything
      // that isn't one. Only used to tell two identical-looking entries
      // apart when building a 'list' field's id (see fieldsFor).
      index: opts.index,
      // The full key path under the service for a LEAVES sub-value —
      // ['healthcheck', 'interval'] — null for everything else. This is what
      // lets setPart() reach addNested()/removeKey() instead of the flat,
      // one-key writes the rest of the form uses.
      path: opts.path || null,
      // 'mode' | 'command' | null. healthcheck.test is one file line shown as
      // two fields (see harvestHealthTest()), so setPart() needs to know
      // which half a field is before it can read the other half and write
      // them back together.
      testPart: opts.testPart || null
    };
  }

  function lockedTarget(binder, key, range, reason, raw, listKey) {
    return target(binder, key, { range: range, locked: true, lockReason: reason, raw: raw || '', listKey: listKey });
  }

  function harvestList(out, binder, pair, splitter, lines, listKey) {
    var v = pair.value;
    if (!v) return;
    if (v.kind === 'opaque') {
      out.push(lockedTarget(binder, '@' + pair.key,
        { start: pair.leadStart, end: pair.end }, lockReason(v.reason), v.raw, listKey));
      return;
    }
    if (v.kind !== 'seq') return;

    for (var i = 0; i < v.items.length; i++) {
      var it = v.items[i];
      var range = { start: it.leadStart, end: it.end };

      // A dash with nothing after it. newEntry() writes one for the keys whose
      // box is a suggestion list, where a placeholder would hide the very
      // suggestions the Add button was pressed to see — so it has to come back
      // as an empty box to type into, not as a locked row. The spot is
      // zero-width at the column just past the dash, so typing fills the line
      // in rather than replacing anything. A dash with no space after it has
      // nowhere to put a value and stays locked, as does an empty entry under
      // ports/volumes/devices, where the box is one half of a pair and an
      // empty half says nothing about which half is missing.
      if (binder === 'list' && !it.value && it.contentCol > it.indent + 1) {
        out.push(target(binder, '', {
          parts: { value: part('', { line: it.start, col: it.contentCol, len: 0, style: 'plain', text: '' }) },
          range: range, listKey: listKey, index: i
        }));
        continue;
      }

      if (!it.value || it.value.kind === 'opaque') {
        out.push(lockedTarget(binder, '@' + pair.key + '#' + i, range,
          lockReason(it.value ? it.value.reason : 'unparsable'),
          it.value ? it.value.raw : '', listKey));
        continue;
      }

      if (it.value.kind === 'map') {
        // A 'list' binder has no long form — {target:, ...} is a ports/volumes
        // thing — except secrets:/configs:, whose long form names itself with
        // a source: scalar the row can bind to exactly the way a short-form
        // entry's own value does, keeping its declared-name dropdown; target,
        // uid, gid and mode become B3-style extras. Nothing else sharing this
        // binder (networks, depends_on, profiles...) ever writes a seq item
        // this way, so everything else here still has no name to show it by.
        if (binder === 'list') {
          if (listKey === 'secrets' || listKey === 'configs') {
            var srcPair = it.value.pairs['source'];
            var srcNode = srcPair && srcPair.value && srcPair.value.kind === 'scalar' ? srcPair.value : null;
            if (srcNode) {
              var st = target(binder, srcNode.value, {
                parts: { value: part(srcNode.value, scalarSpot(srcNode)) },
                range: range,
                comment: readComment(srcNode.comment),
                commentSpot: commentSpot(srcNode, lines),
                listKey: listKey,
                index: i
              });
              st.longForm = true;
              harvestLongExtras(st, it.value, ['source'], lines);
              out.push(st);
              continue;
            }
            var span2 = lines.slice(it.start, it.end);
            var raw2 = span2.map(function (l) { return l.slice(it.indent); }).join('\n');
            out.push(lockedTarget(binder, '@' + pair.key + '#' + i, range,
              'this entry does not say which ' + (listKey === 'secrets' ? 'secret' : 'config') + ' it uses',
              raw2, listKey));
            continue;
          }
          var span = lines.slice(it.start, it.end);
          var raw = span.map(function (l) { return l.slice(it.indent); }).join('\n');
          out.push(lockedTarget(binder, '@' + pair.key + '#' + i, range,
            'this entry is written as a block of its own', raw, listKey));
          continue;
        }
        harvestLongForm(out, binder, it, range, lines, listKey, i);
        continue;
      }
      if (it.value.kind !== 'scalar') continue;

      var s = splitter(it.value.value, scalarSpot(it.value));
      if (!s) continue;
      out.push(target(binder, s.key, {
        parts: s.parts || { host: s.host, container: s.container },
        mode: s.mode,
        range: range,
        comment: readComment(it.value.comment),
        commentSpot: commentSpot(it.value, lines),
        lockReason: s.hostNote || '',
        listKey: listKey,
        index: i
      }));
    }
  }

  // The spelled-out forms: {target, published, protocol} for a port,
  // {type, source, target} for a volume. Here the two halves are separate
  // scalars on separate lines, so each part addresses its own.
  function harvestLongForm(out, binder, item, range, lines, listKey, index) {
    var map = item.value;
    var pick = function (k) {
      var p = map.pairs[k];
      return p && p.value && p.value.kind === 'scalar' ? p.value : null;
    };

    var tgt = pick('target');
    if (!tgt) {
      // No container-side target: line means Docker refuses the entry
      // outright, so this is invalid compose, not a form limitation — locked
      // rather than dropped, so the reader can see what the file actually
      // says here, the same treatment the map branch above already gives a
      // shape harvestLongForm cannot read at all.
      var span = lines.slice(item.start, item.end);
      var raw = span.map(function (l) { return l.slice(item.indent); }).join('\n');
      out.push(lockedTarget(binder, '@' + listKey + '#' + index, range,
        binder === 'port'
          ? 'this entry does not say which port inside the container to use'
          : 'this mount does not say where it goes in the container',
        raw, listKey));
      return;
    }

    // The note belongs to the entry as a whole, so it rides on the first line.
    var note = { comment: readComment(tgt.comment), spot: commentSpot(tgt, lines) };

    if (binder === 'port') {
      var pub = pick('published'), proto = pick('protocol');
      var t = target('port', portKey(tgt.value + (proto ? '/' + proto.value : '')), {
        parts: {
          host:      part(pub ? pub.value : '', pub ? scalarSpot(pub) : null),
          container: part(tgt.value, scalarSpot(tgt)),
          // Bare word on its own line, unlike the short form's slash-carrying
          // part below — no separator to strip or restore.
          proto:     part(proto ? proto.value : '', proto ? scalarSpot(proto) : null)
        },
        range: range, comment: note.comment, commentSpot: note.spot,
        // Matched by its exact text in buildForm's network-kind pass — see
        // the note beside the short-form wording above.
        lockReason: pub ? '' : 'no host port is set here',
        listKey: listKey,
        index: index
      });
      // Tells fieldsFor()/choiceFor() this row's proto part is the bare-word
      // long form, not the short form's slash-carrying one — see stacks.js's
      // choiceFor().
      t.longForm = true;
      harvestLongExtras(t, map, ['target', 'published', 'protocol'], lines);
      out.push(t);
      return;
    }

    var src = pick('source'), ro = pick('read_only');
    var vt = target(binder, tgt.value, {
      parts: {
        host:      part(src ? src.value : '', src ? scalarSpot(src) : null),
        container: part(tgt.value, scalarSpot(tgt))
      },
      mode: ro && /^(true|yes)$/i.test(ro.value) ? 'ro' : '',
      range: range, comment: note.comment, commentSpot: note.spot,
      lockReason: src ? '' : 'this mount has no source path to edit',
      listKey: listKey,
      index: index
    });
    vt.longForm = true;
    harvestLongExtras(vt, map, ['source', 'target'], lines);
    out.push(vt);
  }

  // Everything under a long-form port/mount item that the main boxes above
  // do not already own: a direct scalar child becomes a part named after its
  // key, and a direct map child (bind:, tmpfs:, volume:) is walked one level
  // further, becoming a 'parent.child' part — bind.propagation, tmpfs.size.
  // One level only. Anything else here (a list, something the parser sealed,
  // a map nested deeper than that) has no single line the form can bind to,
  // so it becomes a locked part instead — named, showing the file's own text
  // and why it cannot be edited here, in file order among the editable ones.
  function harvestLongExtras(t, map, owned, lines) {
    var extras = [];
    for (var i = 0; i < map.keys.length; i++) {
      var key = map.keys[i];
      if (owned.indexOf(key) >= 0) continue;
      var p = map.pairs[key];
      if (!p.value) continue;

      if (p.value.kind === 'scalar') {
        t.parts[key] = part(p.value.value, scalarSpot(p.value));
        extras.push(key);
        continue;
      }
      if (p.value.kind === 'map') {
        for (var j = 0; j < p.value.keys.length; j++) {
          var key2 = p.value.keys[j];
          var p2 = p.value.pairs[key2];
          if (p2.value && p2.value.kind === 'scalar') {
            var name = key + '.' + key2;
            t.parts[name] = part(p2.value.value, scalarSpot(p2.value));
            extras.push(name);
          } else {
            // A grandchild that is not a scalar — bind.options is the shape
            // this exists for. Locked rather than a generic notice, same as
            // the direct-child case below, so the reader sees what is there
            // instead of just being told something is.
            var name2 = key + '.' + key2;
            t.parts[name2] = lockedPart(unreadableRaw(p2, lines), unreadableWhy(p2));
            extras.push(name2);
          }
        }
        continue;
      }
      // A direct child that is neither a scalar nor a map — a list such as
      // aliases: or link_local_ips:. No single line to bind a box to, so the
      // row shows the file's own text and why, the same treatment an
      // unreadable SETTINGS key gets from settingTarget().
      t.parts[key] = lockedPart(unreadableRaw(p, lines), unreadableWhy(p));
      extras.push(key);
    }
    t.longExtras = extras;
  }

  // environment and labels, which compose accepts as either a mapping or a
  // list of NAME=value strings.
  function harvestPairs(out, binder, pair, lines) {
    var v = pair.value;
    if (!v) return;

    if (v.kind === 'opaque') {
      out.push(lockedTarget(binder, '@' + pair.key,
        { start: pair.leadStart, end: pair.end }, lockReason(v.reason), v.raw));
      return;
    }

    var i;
    if (v.kind === 'map') {
      for (i = 0; i < v.keys.length; i++) {
        var p = v.pairs[v.keys[i]];
        var range = { start: p.leadStart, end: p.end };
        if (!p.value || p.value.kind !== 'scalar') {
          out.push(lockedTarget(binder, p.key, range,
            lockReason(p.value ? p.value.reason : 'unparsable'),
            p.value ? p.value.raw : ''));
          continue;
        }
        out.push(target(binder, p.key, {
          parts: {
            name:  part(p.key, keySpot(p)),
            value: part(p.value.value, scalarSpot(p.value))
          },
          range: range,
          comment: readComment(p.value.comment),
          commentSpot: commentSpot(p.value, lines),
          index: i
        }));
      }
      return;
    }

    if (v.kind !== 'seq') return;
    for (i = 0; i < v.items.length; i++) {
      var it = v.items[i];
      var r = { start: it.leadStart, end: it.end };
      if (!it.value || it.value.kind !== 'scalar') {
        out.push(lockedTarget(binder, '@' + pair.key + '#' + i, r,
          lockReason(it.value ? it.value.reason : 'unparsable'),
          it.value ? it.value.raw : ''));
        continue;
      }
      var eq   = it.value.value.indexOf('=');
      var name = eq < 0 ? it.value.value : it.value.value.slice(0, eq);
      var val  = eq < 0 ? '' : it.value.value.slice(eq + 1);
      var spot = scalarSpot(it.value);

      // "- FOO" with no "=" is compose's "pass this one through from the
      // server's own environment". There is no value here to edit, and writing
      // one back as "FOO=" would change what the line means.
      out.push(target(binder, name, {
        parts: eq < 0
          ? { name: part(name, spot), value: part('', null) }
          : { name:  part(name, spot, '', '=' + val),
              value: part(val, spot, name + '=') },
        range: r,
        comment: readComment(it.value.comment),
        commentSpot: commentSpot(it.value, lines),
        lockReason: eq < 0 ? 'this one takes its value from the server’s environment' : '',
        index: i
      }));
    }
  }

  // The two things an unreadable pair needs shown, split out of
  // settingTarget() so harvestLongExtras() can give an unreadable child of a
  // long-form entry the same locked-row treatment instead of a generic
  // "ask the Compose view" sentence (PLAN_34 phase 6).
  //
  // A command spelled out as a list of arguments is a perfectly ordinary
  // thing to find, so say that rather than falling back on "the form cannot
  // read this", which sounds like the file is wrong.
  function unreadableWhy(p) {
    return !p.value ? 'this setting has no value'
         : p.value.kind === 'seq' ? 'this is written as a list of separate items'
         : p.value.kind === 'map' ? 'this is written as a block of its own'
         : lockReason(p.value.reason);
  }

  // Only a sealed node carries `raw`. A seq or map was parsed properly and
  // has none, so a command written as a list would otherwise reach the form
  // as an empty code block. Either way the text shown is the file's own
  // lines less the key's own indent, so a command reads as a command rather
  // than as a fragment of a file — and so the two ways of writing one over
  // several lines, a list and a block scalar, look the same on screen.
  function unreadableRaw(p, lines) {
    var span = p.value && p.value.raw ? p.value.raw.split('\n')
                                      : lines.slice(p.start, p.end);
    return span.map(function (l) { return l.slice(p.indent); }).join('\n');
  }

  // One SETTINGS key that IS present in the file, as either an editable
  // target or a locked one. Shared by the ALWAYS loop and the file-order
  // loop below so the two can never drift apart.
  function settingTarget(p, key, lines) {
    var range = { start: p.leadStart, end: p.end };
    if (p.value && p.value.kind === 'scalar') {
      return target('setting', key, {
        parts: { value: part(p.value.value, scalarSpot(p.value)) },
        range: range,
        comment: readComment(p.value.comment),
        commentSpot: commentSpot(p.value, lines)
      });
    }
    return lockedTarget('setting', key, range, unreadableWhy(p), unreadableRaw(p, lines));
  }

  // healthcheck: and deploy: are 'block' shape — a map that has editable
  // leaves inside it. harvestLeaves() (below) now harvests every LEAVES path
  // up front, present or not, so this only has two jobs left: cover every
  // direct child LEAVES does not name (deploy.replicas), and — for
  // declaredFields()'s DECL_LEAVES call only — do the leaf walk itself,
  // since a declaration's driver/internal/etc. never gets the "always
  // offered" treatment harvestLeaves gives healthcheck/deploy. The parent
  // key itself emits nothing here, which is what stops it also reaching the
  // catch-all and rendering twice.
  // `table`/`lookupKey` let declaredFields() point this at DECL_LEAVES under
  // a lookup key ('networks') that differs from the target prefix it writes
  // ('networks.frontend_net'); the plain call (table/lookupKey both omitted)
  // still needs the same walk to know which direct children the default
  // LEAVES table already accounts for, but leaves emitting them to
  // harvestLeaves so a present leaf never appears as two fields.
  function harvestBlock(out, key, p, lines, table, lookupKey) {
    if (!p.value || p.value.kind !== 'map') { out.push(settingTarget(p, key, lines)); return; }

    var leaves = (table || LEAVES)[lookupKey || key] || {};
    var covered = [];

    for (var subPath in leaves) {
      if (!leaves.hasOwnProperty(subPath)) continue;
      var segs = subPath.split('.'), node = p.value, leafPair = null, ok = true;
      for (var i = 0; i < segs.length; i++) {
        if (!node || node.kind !== 'map') { ok = false; break; }
        leafPair = node.pairs[segs[i]];
        if (!leafPair) { ok = false; break; }
        node = leafPair.value;
      }

      // healthcheck.test is harvested by harvestHealthTest() (see
      // harvestLeaves()) whenever it can be confidently read, whatever shape
      // it is written in — not only when it happens to be a scalar. Marking
      // it covered here on the same terms stops this function's own
      // uncovered-children pass below from also emitting a third, locked
      // 'healthcheck.test' field alongside the two live ones.
      if (!table && key === 'healthcheck' && subPath === 'test') {
        if (ok && leafPair.value && readTest(leafPair)) covered.push(key + '.' + subPath);
        continue;
      }

      if (!ok || !leafPair.value || leafPair.value.kind !== 'scalar') continue;
      if (table) out.push(settingTarget(leafPair, key + '.' + subPath, lines));
      covered.push(key + '.' + subPath);
    }

    for (var c = 0; c < p.value.keys.length; c++) {
      var childName = p.value.keys[c];
      var childTarget = key + '.' + childName;
      var already = false;
      for (var j = 0; j < covered.length; j++) {
        if (covered[j] === childTarget || covered[j].indexOf(childTarget + '.') === 0) { already = true; break; }
      }
      if (!already) {
        var childField = settingTarget(p.value.pairs[childName], childTarget, lines);
        if (SWARM_ONLY.hasOwnProperty(childTarget)) {
          childField.advice.push('Docker ignores this unless the server is part of a swarm cluster, so setting it here has no effect');
        }
        out.push(childField);
      }
    }
  }

  // Every LEAVES path becomes exactly one field, whether or not the file has
  // it — the fixed-pass shape ALWAYS_KEYS above already uses, and for the
  // same reason: a service's field set (and so its tick-box groups, Phase 3)
  // must not change shape depending on what the file happens to contain.
  // A leaf actually in the file (a scalar) reads as an ordinary setting; one
  // genuinely missing gets a blank field carrying the `path` addNested()
  // needs to create it. A leaf that IS present but not a plain scalar — sealed,
  // a bare key with nothing under it, or a block of its own — gets neither:
  // saying nothing here leaves it to harvestBlock's second loop, which shows
  // it as its own (locked) field exactly as it did before this pass existed,
  // and avoids two fields ever claiming the same id.
  //
  // A block key that exists but is not a map at all (an anchor, alias, flow
  // map or scalar) is left alone completely — harvestBlock's own first line
  // shows it whole and read-only, and offering a "create" box into something
  // sealed would invite writing inside it, which nothing here can do safely.
  function harvestLeaves(out, serviceMap, lines) {
    for (var blockKey in LEAVES) {
      if (!LEAVES.hasOwnProperty(blockKey)) continue;
      var p = serviceMap.pairs[blockKey];
      var blockMap = p && p.value && p.value.kind === 'map' ? p.value : null;
      if (p && p.value && !blockMap) continue;

      var leaves = LEAVES[blockKey];
      for (var subPath in leaves) {
        if (!leaves.hasOwnProperty(subPath)) continue;
        var segs = subPath.split('.'), node = blockMap, leafPair = null, ok = !!blockMap;
        for (var i = 0; ok && i < segs.length; i++) {
          if (!node || node.kind !== 'map') { ok = false; break; }
          leafPair = node.pairs[segs[i]];
          if (!leafPair) { ok = false; break; }
          node = leafPair.value;
        }

        // healthcheck.test is one file line but two fields (the mode and the
        // command) — see harvestHealthTest() below — so it is pulled out
        // ahead of the generic one-leaf-one-field handling every other
        // LEAVES path gets.
        if (blockKey === 'healthcheck' && subPath === 'test') {
          harvestHealthTest(out, ok, leafPair, lines);
          continue;
        }

        var fullTarget = blockKey + '.' + subPath;
        var fullPath = [blockKey].concat(segs);

        if (ok && leafPair.value && leafPair.value.kind === 'scalar') {
          var t = settingTarget(leafPair, fullTarget, lines);
          t.path = fullPath;
          out.push(t);
        } else if (!ok) {
          out.push(target('setting', fullTarget, {
            parts: { value: part('', null) }, range: null, absent: true, path: fullPath
          }));
        }
      }
    }
  }

  /* ---- healthcheck.test: read as {mode, command}, written back as one line
   * ----------------------------------------------------------------------
   * A one-line flow list — ["CMD", "curl", "-f", "..."] — is the shape most
   * files use, and the parser seals it (scanValue, reason 'flow') because a
   * flow collection has its own quoting rules this parser does not attempt
   * to edit in place. PLAN_7.md section 2 weighs teaching the parser to open
   * a flow sequence against replacing the whole line on write, and lands on
   * the smaller of the two: readTest() below reads all four real shapes,
   * including the flow one off its own sealed .raw text, and writeTest()
   * (further down, beside the other structural writes) replaces the line
   * wholesale rather than editing inside it.
   */

  // What separates one piece of a healthcheck test line from the next.
  // Shared with commandSay()'s splitter in stacks.js — see splitQuoted()
  // below for why that lives here now rather than in two places.
  var SEP_WS    = /^\s/;          // argv on one line
  var SEP_COMMA = /^,/;           // a ["a", "b"] flow list

  // JSON's own backslash escapes, decoded inline by splitQuoted() below —
  // \u is deliberately not handled (real command text never needs it, and a
  // half-decoded \uXXXX is a smaller wrong than crashing on one).
  var JSON_ESCAPE = { '"': '"', '\\': '\\', '/': '/', n: '\n', t: '\t', r: '\r', b: '\b', f: '\f' };

  // The one quoted-token splitter every argv shape in this file (and
  // stacks.js's commandSay()) is built from. Walks the string treating ' and
  // " as opening and closing a quoted run, and only looks for a separator
  // outside one — so `-c "a && b"` is not chopped on its own spaces. Quote
  // characters are consumed, never kept, so tokens come back already
  // unwrapped. An unclosed quote means the text was never meant to be split
  // this way at all, so the whole thing is abandoned (null) rather than
  // guessed at.
  //
  // A double-quoted run also decodes backslash escapes as it goes — the only
  // way writeTest()'s own JSON.stringify'd elements (a command holding a
  // literal quote or backslash) can be read back at all. Single-quoted YAML
  // has no backslash escaping, so this only applies inside a double-quoted
  // run.
  //
  // Originally written in stacks.js for commandSay()'s plain-English gloss;
  // moved here because readTest()/writeTest() need the exact same splitter,
  // and stacks.js now calls this copy rather than keeping a second one.
  function splitQuoted(str, sep) {
    // `started` tracks whether the current token has any content behind it —
    // opening a quote counts even if nothing is typed inside it. Pushing on
    // `buf` being truthy (the old test) silently dropped an explicitly
    // quoted empty string, which is a real, empty argument; only a run of
    // separators with nothing between them should yield no token at all.
    var tokens = [], buf = '', quote = '', started = false, i = 0, m;
    while (i < str.length) {
      var ch = str.charAt(i);
      if (quote) {
        if (quote === '"' && ch === '\\' && i + 1 < str.length) {
          var esc = str.charAt(i + 1);
          buf += JSON_ESCAPE[esc] !== undefined ? JSON_ESCAPE[esc] : esc;
          i += 2;
          continue;
        }
        if (ch === quote) quote = ''; else buf += ch;
        i++;
        continue;
      }
      if (ch === '"' || ch === "'") { quote = ch; started = true; i++; continue; }
      m = sep ? sep.exec(str.slice(i)) : null;
      if (m) {
        if (started) { tokens.push(buf); buf = ''; started = false; }
        i += m[0].length;
        continue;
      }
      buf += ch;
      // Padding alone never starts a token, or the space after a trailing
      // comma in `["a", "b", ]` would come back as a phantom empty item.
      if (!/\s/.test(ch)) started = true;
      i++;
    }
    if (quote) return null;
    if (started) tokens.push(buf);
    return tokens;
  }

  // Reads the argv out of a sealed flow list's own source text — "key: [...]"
  // as line one, same as a locked command/entrypoint's raw. Returns null
  // rather than the empty list when the text does not open with '[' at all,
  // so a caller never mistakes "could not find one" for "found an empty one".
  function parseFlowList(raw) {
    var idx = raw.indexOf(':');
    if (idx < 0) return null;
    var nl = raw.indexOf('\n');
    var lineOneTail = (nl < 0 ? raw.slice(idx + 1) : raw.slice(idx + 1, nl))
                        .replace(/^\s+|\s+$/g, '');
    if (lineOneTail.charAt(0) !== '[') return null;

    var fullTail = raw.slice(idx + 1);
    var open = fullTail.indexOf('['), close = fullTail.lastIndexOf(']');
    if (close < open) return null;

    var toks = splitQuoted(fullTail.slice(open + 1, close), SEP_COMMA);
    if (toks === null) return null;
    var out = [];
    for (var i = 0; i < toks.length; i++) {
      // Trimmed, but kept even when empty — an explicitly quoted "" is a
      // real argument (see splitQuoted); only a trailing-comma leftover with
      // nothing typed after it (never quoted) fails to reach here at all.
      out.push(toks[i].replace(/^\s+|\s+$/g, ''));
    }
    return out.length ? out : null;
  }

  // The first element of a healthcheck argv is a mode word, not an argument —
  // shared by the flow and block-seq shapes, which only differ in how the
  // argv was found. CMD-SHELL takes exactly one argument (the whole shell
  // line); anything else there is not a shape this can confidently read.
  function argvToTest(argv) {
    if (!argv.length) return null;
    var head = argv[0].toUpperCase();
    if (head === 'NONE') return { mode: 'none', command: '' };
    if (head === 'CMD-SHELL') return argv.length === 2 ? { mode: 'shell', command: argv[1] } : null;
    if (head === 'CMD') return argv.length > 1 ? { mode: 'cmd', command: argv.slice(1).join(' ') } : null;
    return null;
  }

  // Reads healthcheck.test as { mode: 'shell'|'cmd'|'none', command: string },
  // across every shape a real compose file uses. Anything not confidently
  // read — an anchor, an alias, a multi-line scalar written oddly — returns
  // null, and the caller (harvestHealthTest) leaves it to the existing
  // locked/read-only path rather than guessing.
  function readTest(pair) {
    var v = pair && pair.value;
    if (!v) return null;

    if (v.kind === 'scalar') {
      // A bare string means CMD-SHELL by compose's own rule. An unquoted
      // NONE is the one exception — PLAN_8.md treats it the same as the
      // list form ["NONE"] — but a QUOTED "NONE" was written as a literal
      // string on purpose and is read as a (very odd) shell command instead.
      if (v.style === 'plain' && /^NONE$/i.test(v.value)) return { mode: 'none', command: '' };
      return { mode: 'shell', command: v.value };
    }

    if (v.kind === 'seq') {
      var argv = [];
      for (var i = 0; i < v.items.length; i++) {
        var it = v.items[i].value;
        if (!it || it.kind !== 'scalar') return null;
        argv.push(it.value);
      }
      return argvToTest(argv);
    }

    if (v.kind === 'opaque' && v.reason === 'flow') {
      var flow = parseFlowList(v.raw);
      return flow ? argvToTest(flow) : null;
    }

    return null;
  }

  // healthcheck.test's own two fields — "How the check runs" (the mode) and
  // "The check itself" (the command) — rather than one row, so both are
  // ordinary label/value/note rows and fieldHtml needs no new branch; CHOICES
  // (stacks.js) turns the mode one into a dropdown the same way any other
  // setting field's does.
  //
  // Both describe one physical line, so only one may own it for the things
  // that make no sense done twice. The command field gets the real
  // commentSpot (which resolves to a real spot only when the line is a plain
  // scalar — commentSpot() itself already returns null for anything else)
  // and the real range; boxHtml()/noteBoxHtml() already disable the note box
  // when commentSpot is null, so nothing new is needed there. The mode
  // field's commentSpot and range are always null — every other field's
  // range is unique, and giving both fields the same span would make the
  // Compose view's click-to-scroll ambiguous about which row it means.
  //
  // ok===true but readTest() returning null means there IS a test: line but
  // this cannot confidently read it — nothing is pushed here in that case,
  // and harvestBlock's own uncovered-children pass shows it whole and locked,
  // exactly as before this function existed.
  function harvestHealthTest(out, ok, leafPair, lines) {
    var read = ok ? readTest(leafPair) : null;
    if (ok && !read) return;

    var path  = ['healthcheck', 'test'];
    var range = ok ? { start: leafPair.leadStart, end: leafPair.end } : null;
    // Truthy but otherwise inert: the real edit happens in writeTest() via
    // testPart, never through this spot. It only has to (a) make the row
    // read as present the way every other in-file field does (see
    // fieldsFor()'s `single` check), and (b) point at a real line, so the
    // screenshot-sanitise pass — which reads spot.line/col if this field is
    // ever marked secret — cannot be handed a line that does not exist.
    var spot = ok ? { line: leafPair.start, col: 0, len: 0, style: 'plain', text: '' } : null;
    var isScalarComment = ok && leafPair.value && leafPair.value.kind === 'scalar';

    out.push(target('setting', 'healthcheck.test.mode', {
      parts: { value: part(read ? read.mode : '', spot) },
      range: null, absent: !ok, path: path, testPart: 'mode'
    }));
    out.push(target('setting', 'healthcheck.test.command', {
      parts: { value: part(read ? read.command : '', spot) },
      range: range, absent: !ok, path: path, testPart: 'command',
      comment: isScalarComment ? readComment(leafPair.value.comment) : undefined,
      commentSpot: ok ? commentSpot(leafPair.value, lines) : null
    }));
  }

  // Long-form depends_on: one field per dependency, each carrying its name
  // (a key, not a value) plus its condition, with restart/required folded
  // away below. PLAN_7.md is firm that this form and the short list form
  // (harvestList, above) are alternatives never to be converted between.
  //
  // A dependency written any way this cannot confidently open — the inline
  // flow form (db: {condition: ...}), or anything stranger — locks and stays
  // read-only, same as a sealed value everywhere else in this file.
  //
  // A name with nothing under it at all ("db:", value null) is legal-ish:
  // compose's own schema wants a condition, but nothing stops it being left
  // out. It is not special-cased — every lookup below already copes with
  // `depMap` being null, so it reads exactly like a map missing all three
  // settings, which is what it is.
  function harvestDependsLong(out, pair, lines) {
    var map = pair.value;
    for (var i = 0; i < map.keys.length; i++) {
      var name = map.keys[i];
      var depPair = map.pairs[name];
      var v = depPair.value;

      if (v && v.kind !== 'map') {
        var raw = v.raw || lines.slice(depPair.start, depPair.end)
                    .map(function (l) { return l.slice(depPair.indent); }).join('\n');
        out.push(lockedTarget('depends', 'depends_on.' + name,
          { start: depPair.leadStart, end: depPair.end },
          v.kind === 'opaque' ? lockReason(v.reason) : 'this is written in a way the form cannot read',
          raw));
        continue;
      }

      var depMap = v;
      var condPair = depMap ? depMap.pairs['condition'] : null;
      var condNode = condPair && condPair.value && condPair.value.kind === 'scalar' ? condPair.value : null;

      var row = target('depends', 'depends_on.' + name, {
        parts: {
          name:  part(name, keySpot(depPair)),
          value: condNode ? part(condNode.value, scalarSpot(condNode)) : part('', null)
        },
        range: { start: depPair.leadStart, end: depPair.end },
        comment: condNode ? readComment(condNode.comment) : undefined,
        commentSpot: condNode ? commentSpot(condNode, lines) : null,
        path: ['depends_on', name, 'condition']
      });
      // Namespace for the name part's dropdown (stacks.js's fromChoice()) —
      // set directly rather than through a listKey, since listKey also drives
      // the 1e dangling-reference check against parts.value, which here holds
      // the condition, not a reference at all (buildForm excludes binder
      // 'depends' from that check for exactly this reason).
      row.from = 'services';
      out.push(row);

      for (var fk in DEPENDS_LEAVES) {
        if (!DEPENDS_LEAVES.hasOwnProperty(fk)) continue;
        var fPair = depMap ? depMap.pairs[fk] : null;
        var fNode = fPair && fPair.value && fPair.value.kind === 'scalar' ? fPair.value : null;
        var fRow = target('depends', 'depends_on.' + name + '.' + fk, {
          parts: { value: fNode ? part(fNode.value, scalarSpot(fNode)) : part('', null) },
          range: fNode ? { start: fPair.leadStart, end: fPair.end } : null,
          comment: fNode ? readComment(fNode.comment) : undefined,
          commentSpot: fNode ? commentSpot(fNode, lines) : null,
          path: ['depends_on', name, fk],
          absent: !fNode
        });
        fRow.fold = true;
        out.push(fRow);
      }
    }
  }

  // networks: written as a map — one entry per network this service attaches
  // to, rather than a bare list of names. Same "list written as a map" shape
  // harvestDependsLong just handled, so it copies that shape: the name is the
  // mapping key (bound via keySpot() as parts.value, the row's one box, so
  // renaming it rewrites the key), and everything under it — the fixed IP a
  // map is usually written for, plus priority, aliases and the rest — is a
  // B3-style extra rather than a leaf table of its own, since there is no
  // fixed set of them worth naming individually.
  // The two extras worth adding from scratch on a network map entry (PLAN_34
  // phase 3c) — a fixed IPv4 address and a hardware address. Everything else
  // an entry can take (priority, aliases, driver_opts…) stays
  // editable-when-present via the ordinary harvestLongExtras() walk below;
  // offering all eight or so blank would be exactly the clutter the plan
  // rules out ("how many blank boxes the fold offers").
  var NETWORK_EXTRA_BLANKS = ['ipv4_address', 'mac_address'];

  // Every scalar-valued extra a network map entry can carry beyond its own
  // name — read by setPart()'s fourth creation case below to know which
  // missing part names are safe to insert as a plain "key: value" line.
  // aliases and link_local_ips are lists and driver_opts is a map, so none of
  // the three belongs here — inserting a bare scalar line under a key that
  // needs a list or a map would write something compose refuses to parse.
  // A superset of NETWORK_EXTRA_BLANKS: only two of these six are ever
  // offered blank in the fold, but all six become writable once a part
  // exists for them — "Free siblings" in the plan.
  var NETWORK_ENTRY_EXTRAS = ['ipv4_address', 'ipv6_address', 'mac_address',
                               'priority', 'gw_priority', 'interface_name'];

  function harvestNetworksMap(out, pair, lines) {
    var map = pair.value;
    for (var i = 0; i < map.keys.length; i++) {
      var name = map.keys[i];
      var netPair = map.pairs[name];
      var v = netPair.value;

      var row = target('list', name, {
        parts: { value: part(name, keySpot(netPair)) },
        range: { start: netPair.leadStart, end: netPair.end },
        listKey: 'networks',
        index: i
      });

      // Every entry is longForm now, even a bare "backend:" with nothing
      // under it — it still gets the two blank extras below, so the "more
      // settings" toggle (gated on f.longForm && f.longExtras.length in
      // stacks.js) has somewhere to hang them.
      row.longForm = true;
      if (v && v.kind === 'map') harvestLongExtras(row, v, [], lines);
      else row.longExtras = [];

      // Offer the fixed address and hardware address blank when the entry
      // does not already have a line for them — `creatable` is what keeps
      // boxHtml() in stacks.js from rendering the box disabled just because
      // it has no spot yet, the same way f.absent/f.path do for a whole field.
      for (var b = 0; b < NETWORK_EXTRA_BLANKS.length; b++) {
        var bk = NETWORK_EXTRA_BLANKS[b];
        if (row.parts[bk]) continue;
        row.parts[bk] = part('', null, '', '', true);
        row.longExtras.push(bk);
      }

      out.push(row);
    }
  }

  function harvest(serviceMap, lines, stackPolicy) {
    var out = [], i, p;

    // The Container group's three rows come first, in a fixed order, whether
    // or not the file has them — so the field count for a service never
    // changes when one of them materialises (see fieldsFor()).
    for (i = 0; i < ALWAYS_KEYS.length; i++) {
      var akey = ALWAYS_KEYS[i];
      var spec = KEYS[akey];
      p = serviceMap.pairs[akey];

      var akeyTarget = p ? settingTarget(p, akey, lines)
                  : target('setting', akey, { parts: { value: part('', null) }, range: null, absent: true });

      // Neither of these is required (PLAN_21 section 1) — an empty image
      // only needs explaining when build: is why it's empty, and an empty
      // container_name is simply Docker's own default naming. image: and
      // build: are not mutually exclusive in compose, so when both are set
      // the note explains what the pair together means instead.
      var akeyVal = akeyTarget.parts.value ? akeyTarget.parts.value.value : null;
      if (akey === 'image' && serviceMap.pairs['build']) {
        if (!akeyVal) {
          akeyTarget.advice.push('this service builds its own image, so this is optional');
        } else {
          akeyTarget.advice.push('this names the image built here, rather than one to pull');
        }
      }
      if (akey === 'container_name' && !akeyVal) {
        akeyTarget.advice.push('leave this empty and Docker names the container itself, from the stack and service names');
      }

      out.push(akeyTarget);
    }

    // Web page port (PLAN_51) — fourth, straight after the three ALWAYS_KEYS
    // rows, so it lands in the Container group in the same fixed-order,
    // whether-or-not-the-file-has-it way those three do.
    out.push(harvestWebui(serviceMap, lines));

    // PLAN_150 phase 4a — the per-container update controls (When, and
    // PLAN_154's three notify switches), straight after the web page port
    // for the same reason: a fixed slot in the Container group whether or
    // not the file has anything to say, so the group's shape never depends
    // on what the file contains. Always mode plus three notify targets, in
    // that order — see harvestUpdatePolicy()'s own return.
    var policy = harvestUpdatePolicy(serviceMap, lines, stackPolicy);
    for (var pi = 0; pi < policy.length; pi++) out.push(policy[pi]);

    harvestLeaves(out, serviceMap, lines);

    // PLAN_176 — the Proxy and DNS group's five fields, straight after the
    // other fixed-slot leaves for the same reason they are fixed: the
    // group's shape must not depend on whether the file already has an
    // expose: block.
    var exposeFields = harvestExpose(serviceMap, lines);
    for (var xi = 0; xi < exposeFields.length; xi++) out.push(exposeFields[xi]);

    for (i = 0; i < serviceMap.keys.length; i++) {
      var key = serviceMap.keys[i];
      if (KEYS[key] && KEYS[key].always) continue;      // already emitted above
      p = serviceMap.pairs[key];
      var s = keySpec(key);

      if (s) {
        if (s.shape === 'list' && s.entry !== 'plain') {
          harvestList(out, s.entry, p, s.entry === 'port' ? splitPortShort : splitPathShort, lines, key);
          continue;
        }
        if (s.shape === 'list' && s.entry === 'plain') {
          if (p.value && p.value.kind === 'seq') { harvestList(out, 'list', p, splitPlain, lines, key); continue; }
          // depends_on and networks are the two 'plain list' keys that can
          // also be written as a map — depends_on one dependency per name
          // (its own condition/restart/required leaves), networks one
          // attachment per name (its own fixed-IP/priority leaves, see
          // harvestNetworksMap). secrets, configs and profiles never take
          // this form.
          if (key === 'depends_on' && p.value && p.value.kind === 'map') {
            harvestDependsLong(out, p, lines);
            continue;
          }
          if (key === 'networks' && p.value && p.value.kind === 'map') {
            harvestNetworksMap(out, p, lines);
            continue;
          }
          out.push(settingTarget(p, key, lines));   // the inline flow form, or anything else unreadable
          continue;
        }
        if (s.shape === 'pairs') {
          harvestPairs(out, key === 'environment' ? 'env' : 'label', p, lines);
          continue;
        }
        if (s.shape === 'scalar') { out.push(settingTarget(p, key, lines)); continue; }
        if (s.shape === 'block') { harvestBlock(out, key, p, lines); continue; }
      }

      // Compose has far more keys than the form has controls, and a key the
      // form says nothing about reads as a key the file does not have. Hand
      // every one left to settingTarget: a scalar becomes an editable
      // Advanced row, a block becomes a read-only one that shows itself and
      // says why.
      if (key === '<<' || key.slice(0, 2) === 'x-') continue;
      out.push(settingTarget(p, key, lines));
    }
    return out;
  }

  /* ---- metadata ---------------------------------------------------------- */

  function flatOf(map) {
    var out = {};
    if (!map || map.kind !== 'map') return out;
    for (var i = 0; i < map.keys.length; i++) {
      var p = map.pairs[map.keys[i]];
      if (!p.value) continue;
      if (p.value.kind === 'scalar') { out[p.key] = p.value.value; continue; }
      // A description written as a block is still worth showing, even though
      // it is never written back. A wrong guess here costs a rendering, not a
      // file.
      if (p.value.kind === 'opaque' && p.value.reason === 'block-scalar') {
        out[p.key] = p.value.raw.split('\n').slice(1)
                       .map(function (l) { return l.replace(/^\s{0,20}/, ''); })
                       .join('\n').replace(/^\n+|\n+$/g, '');
      }
    }
    return out;
  }

  /* ---- the comment on a line is that field's note ------------------------
   *
   * There is deliberately no per-field block in x-unraid. Restating a port
   * that is already declared six lines above, purely to hang a title on it, is
   * duplication that can only ever drift out of step with the thing it
   * describes. The file's own comment says what the value is for, which is
   * what a comment is already there to do — so the form shows it, and typing
   * in the form writes it back as that comment.
   *
   * Two markers ride at the END of it, after the prose, where they stay out of
   * the way of the sentence someone actually wrote:
   *
   *     ADMIN_PASSWORD: hunter2   # the login password -!S
   *     WEBUI_PORT: "8096"        # the page you open -!R
   *
   *   -!S  this value is a secret — hide it when Sanitise is on
   *   -!R  this value must not be left empty
   *
   * These are the only two judgements that cannot be worked out from the file
   * itself, which is why they are the only two written down. Nothing is ever
   * guessed from a variable's name.
   */

  var MARKERS = { S: 'secret', R: 'required' };
  var MARKER_RE = /[ \t]*-!([SR])$/;

  function readComment(raw) {
    var out = { secret: false, required: false, note: '' };
    if (!raw) return out;

    var hash = raw.indexOf('#');
    if (hash < 0) return out;

    var body = raw.slice(hash + 1).replace(/^[ \t]+/, '').replace(/[ \t]+$/, '');

    // Peeled off the end one at a time, so the order they were written in does
    // not matter and either may appear alone.
    var m;
    while ((m = MARKER_RE.exec(body))) {
      out[MARKERS[m[1]]] = true;
      body = body.slice(0, m.index);
    }

    out.note = body.replace(/[ \t]+$/, '');
    return out;
  }

  function emitComment(note, secret, required, pad) {
    var flags = (secret ? ' -!S' : '') + (required ? ' -!R' : '');
    if (!note && !flags) return '';
    return (pad || '  ') + '# ' + (String(note || '') + flags).replace(/^[ \t]+/, '');
  }

  // Where a line's comment sits, and where one would go if it had none.
  function commentSpot(node, lines) {
    if (!node || node.kind !== 'scalar') return null;
    var line = lines[node.line];
    var raw  = node.comment || '';
    var col  = raw ? node.commentCol : line.length;
    var pad  = raw ? /^[ \t]*/.exec(raw)[0] : '  ';
    return { line: node.line, col: col, len: line.length - col, pad: pad, text: line.slice(col) };
  }

  /* ---- inference --------------------------------------------------------- */

  function humanise(text) {
    var words = String(text).split(/[\/_\-.]+/).filter(Boolean).map(function (w) {
      if (/^[A-Z0-9]+$/.test(w) && w.length <= 5) return w;
      return w.replace(/([a-z0-9])([A-Z])/g, '$1 $2')
              .split(/\s+/)
              .map(function (s) { return s.charAt(0).toUpperCase() + s.slice(1); })
              .join(' ');
    });
    return words.join(' ');
  }

  function inferTitle(t) {
    // healthcheck.test's own two fields — checked ahead of the dotted-path
    // lookup below, which cannot find a title for '.mode'/'.command' since
    // LEAVES only names the whole leaf ('test'), not its two halves.
    if (t.testPart === 'mode') return 'How the check runs';
    if (t.testPart === 'command') return 'The check itself';
    // x-unraid.webui has a dot, so without this it would fall to the
    // dotted-path branch below, find no 'x-unraid' entry in LEAVES, and
    // humanise its way to 'Webui' (PLAN_51).
    if (t.target === 'x-unraid.webui') return 'Web page port';
    // The two per-container update-policy rows (PLAN_150 phase 4a) — same
    // reason: a dotted target with no 'x-unraid' entry in LEAVES would
    // otherwise humanise to something like 'Update Mode'.
    if (t.target === 'x-unraid.update.mode') return 'When';
    // PLAN_155's Notifications row — one field for all three switches now,
    // so there is one title rather than a per-event lookup.
    if (t.target === 'x-unraid.update.notify') return 'Notifications';
    // The Proxy and DNS group's own five fields (PLAN_176) — same reason as
    // webui/update above, and EXPOSE_LEAVES itself is not consulted here
    // because it is keyed by the bare leaf name, not the dotted target this
    // lookup is given.
    if (t.target === 'x-unraid.expose.domain')      return 'Domain name';
    if (t.target === 'x-unraid.expose.certificate')  return 'Certificate';
    if (t.target === 'x-unraid.expose.websockets')   return 'WebSockets';
    if (t.target === 'x-unraid.expose.http2')        return 'HTTP/2';
    if (t.target === 'x-unraid.expose.dns')          return 'DNS name';
    if (t.target === 'x-unraid.expose.enabled')      return 'Enabled';
    if (t.binder === 'setting' && KEYS[t.target] && KEYS[t.target].title) return KEYS[t.target].title;
    if (t.binder === 'port') return 'Port ' + t.target.split('/')[0];
    // depends_on's long form: 'depends_on.<name>' titles as the dependency's
    // own name, matching a short-form entry's title; the folded restart/
    // required settings beneath it ('depends_on.<name>.<leaf>') take their
    // title from DEPENDS_LEAVES instead.
    if (t.binder === 'depends') {
      var dsegs = t.target.split('.');
      return dsegs.length > 2 ? (DEPENDS_LEAVES[dsegs[2]] || humanise(dsegs[2])) : humanise(dsegs[1]);
    }
    if (t.target.charAt(0) === '@') return humanise(t.target.slice(1).split('#')[0]);
    // A still-empty list entry has no value to be named after — see
    // harvestList — so it borrows the name of the key it sits under.
    if (t.binder === 'list' && t.target === '') {
      return (KEYS[t.listKey] && KEYS[t.listKey].title) || humanise(t.listKey);
    }
    // A network's own name is a proper noun, not a phrase — humanise() would
    // split Unraid's VLAN names ("br0.2") into "Br0 2", which reads as a
    // different network than the one the file names. This is the service
    // row's own network entry, short form or long; the declaration row sets
    // its title the same way, separately, in declaredFields().
    if (t.binder === 'list' && t.listKey === 'networks') return t.target;
    // A nested leaf's target is dotted — 'healthcheck.interval' — so its
    // title lives in LEAVES rather than KEYS. A dotted target LEAVES does not
    // name (an uncovered child, e.g. deploy.mode) falls back to the heading
    // DESCRIPTIONS already carries for it — via dottedBucket(), the same
    // lookup fieldHelp() uses for the ⓘ bubble — so the row's label agrees
    // with its own help; only a target neither table names falls all the way
    // back to humanising the last segment.
    var dot = t.target.indexOf('.');
    if (t.binder === 'setting' && dot > 0) {
      var block = LEAVES[t.target.slice(0, dot)];
      var title = block && block[t.target.slice(dot + 1)];
      if (title) return title;
      var db = dottedBucket(t.target);
      var info = db && keyInfo(db.key, db.where);
      if (info) return info.title;
      var segs = t.target.split('.');
      return humanise(segs[segs.length - 1]);
    }
    // An undotted setting with no KEYS title still has a written name in
    // DESCRIPTIONS — the same table the ⓘ bubble beside this row reads from
    // — so the label agrees with its own help instead of showing the
    // mechanically humanised key. Extends the dotted branch above, which
    // already does this same lookup via dottedBucket(); this is that pattern
    // for undotted keys, not a new mechanism. Gated on binder === 'setting'
    // because a list entry's target is its own value, and a value that
    // happened to match a compose key name would otherwise be titled as
    // that key.
    if (t.binder === 'setting') {
      var si = keyInfo(t.target, 'service');
      if (si) return si.title;
    }
    return humanise(t.target);
  }

  // The booleans KEYS cannot name, because they are not top-level keys: a
  // leaf under healthcheck:, a dependency's required, a declaration's
  // external/internal/attachable. Without this they are judged by the value
  // they hold, which works while one is written and fails the moment it is
  // not — an absent field has no value to read, so it would fall to 'text',
  // render as a spelling test rather than a list, and write its boolean
  // quoted. Matters most for a DECL_LEAVES leaf harvestDeclLeaves() offers
  // blank (PLAN_34 phase 3b): driver and name are strings and ipam is never
  // offered blank at all, so external/internal/attachable are the only
  // declaration leaves that ever reach this with nothing to sniff a type from.
  function booleanTail(t) {
    var tail = String(t.target).split('.').pop();
    return (t.binder === 'setting'  && tail === 'disable')  ||
           (t.binder === 'depends'  && tail === 'required') ||
           (t.binder === 'declared' && (tail === 'external' || tail === 'internal' || tail === 'attachable'));
  }

  function inferType(t) {
    if (t.binder === 'port') return 'port';
    if (t.target === 'x-unraid.webui') return 'port';
    // Real YAML booleans (PLAN_176), named explicitly the same way webui's
    // port is: booleanTail() below cannot see these, since neither ends in
    // a tail word it knows, and the value-sniffing fallback further down
    // would miss an absent one entirely (there is no value yet to sniff).
    if (t.target === 'x-unraid.expose.websockets' || t.target === 'x-unraid.expose.dns' ||
        t.target === 'x-unraid.expose.enabled' || t.target === 'x-unraid.expose.http2') return 'boolean';
    if (t.binder === 'volume' || t.binder === 'device') return 'path';
    if (t.binder === 'setting' && KEYS[t.target] && KEYS[t.target].type) return KEYS[t.target].type;
    if (t.binder === 'list') return (KEYS[t.listKey] && KEYS[t.listKey].type) || 'text';
    if (booleanTail(t)) return 'boolean';
    var v = t.parts.value ? t.parts.value.value : '';
    if (/^(true|false)$/i.test(v)) return 'boolean';
    if (/^-?\d+$/.test(v)) return 'number';
    return 'text';
  }

  // $$ is an escaped literal dollar, never a variable — strip pairs of it
  // before looking for a real ${...} or bare $VAR reference, so "$$LITERAL"
  // reads as plain text but "$$FOO ${BAR}" still carries the 1f advice.
  function interpolates(s) {
    var stripped = String(s).replace(/\$\$/g, '');
    return /\$\{|\$[A-Za-z_]/.test(stripped);
  }

  // Doubling every $ is the whole fix for PLAN_105: Compose reads a single
  // $ as the start of a variable name at every point a value passes through
  // it, so a literal one only survives written as $$.
  function escapeDollars(s) {
    return String(s).replace(/\$/g, '$$$$');
  }

  // All four hash formats StaXX's own hashing tool makes — and every other
  // common one a person could arrive with — start "$scheme$", and Compose
  // deletes each bare $ before the container ever sees the value (PLAN_105).
  // Matching the scheme name itself, rather than "any dollar", is what keeps
  // this quiet for an ordinary ${VAR} or $VAR reference — those never match.
  // Longer scheme names are listed before any name they start with (argon2id
  // before argon2i, 2y/2b/2a before bare 2) so the alternation cannot stop
  // early and leave a trailing "d" or "y" unaccounted for against the "$"
  // that must follow. A leading "$$" already fails here on its own: the
  // second character has to be one of these scheme names, and none of them
  // starts with "$", so an already-escaped value is never re-flagged.
  var HASH_SCHEME_RE = /^\$(argon2id|argon2i|argon2d|apr1|2y|2b|2a|2|1|5|6|7|y)\$/;
  function hashNeedsEscaping(s) {
    if (typeof s !== 'string') return false;
    return HASH_SCHEME_RE.test(s);
  }

  // A bare $ straight after another dollar's worth of first character —
  // \{ for a deliberate ${...} reference, or a legal name start — is caught
  // below; anything else (a digit, punctuation, whitespace, or the value
  // simply ending) is something Compose cannot read as a variable name at
  // all, so a literal dollar sitting there is silently deleted the same way
  // a hash's dollars are.
  var DOLLAR_RE = /\$(\{|[A-Za-z_][A-Za-z0-9_]*)?/g;

  // dollarsNeedEscaping(value, declared) -> {reason, to} | null
  //
  // PLAN_106: hashNeedsEscaping() alone only ever caught a value that
  // STARTS with a known hash scheme. Measured against real Unraid
  // templates that missed most of the actual damage — a generated
  // password's own random characters carry a literal "$" just as often,
  // and none of them look like a hash. This widens the same question to
  // every dollar Compose cannot read as a working reference: a name
  // nothing in the file declares, or a character straight after the $ that
  // cannot start a variable name at all. Checked first and kept as its own
  // branch so its clearer, hash-specific wording wins over the generic one
  // below when both would otherwise fire.
  //
  // $$ pairs are an escaped literal already and are stripped first, exactly
  // as interpolates() does, so "$$LITERAL" is never touched. `declared` is
  // the set of names this file can actually resolve — built once per parse
  // by the caller (the file's own top-level variables: block, plus any
  // env_file's own names) and handed in here rather than looked up, so this
  // stays pure and the test suite can drive it directly with any set it likes.
  function dollarsNeedEscaping(value, declared) {
    if (typeof value !== 'string') return null;
    if (hashNeedsEscaping(value)) {
      return {
        reason: 'this looks like a password hash — compose reads each dollar sign as ' +
                'the start of a variable name and will strip every one out before the ' +
                'container ever sees the value, so each dollar sign needs writing ' +
                'twice for the hash to arrive intact',
        to: escapeDollars(value)
      };
    }
    var known = declared || {};
    var stripped = value.replace(/\$\$/g, '');
    DOLLAR_RE.lastIndex = 0;
    var m;
    while ((m = DOLLAR_RE.exec(stripped))) {
      var after = m[1];
      if (after === '{') continue;                 // a deliberate ${...} reference — leave it
      // hasOwnProperty rather than a plain lookup: a variable legitimately
      // named "constructor" or "toString" would otherwise read as declared
      // off Object's own prototype, and be left to be silently deleted.
      if (after && Object.prototype.hasOwnProperty.call(known, after)) continue;
      if (after) {
        return {
          reason: 'nothing in this file declares a variable called "' + after + '", so compose ' +
                  'will replace "$' + after + '" with nothing before the container sees the ' +
                  'value — a real dollar sign needs writing twice',
          to: escapeDollars(value)
        };
      }
      var nextCh = stripped.charAt(m.index + 1);
      return {
        reason: 'compose cannot read "$' + nextCh + '" as a variable name, so this value will ' +
                'not arrive as it reads here — a real dollar sign needs writing twice',
        to: escapeDollars(value)
      };
    }
    return null;
  }

  /* ---- putting a service's fields together ------------------------------- */

  // Fields come out in the order the file has them, and everything about them
  // beyond the value is either worked out from the file or read from the
  // comment beside it. There is nothing to match up, so there is nothing to
  // fall out of step.
  function fieldsFor(serviceName, serviceMap, lines, declared, stackPolicy) {
    var targets = harvest(serviceMap, lines, stackPolicy);
    var fields = [];

    for (var i = 0; i < targets.length; i++) {
      var t = targets[i];
      var hasHost = !!(t.parts.host && t.parts.host.spot);
      // A writable name counts. Without it a "- FOO" pass-through row, whose
      // only editable box IS its name, would render locked.
      var single  = !!(t.parts.value && t.parts.value.spot) ||
                    !!(t.parts.name  && t.parts.name.spot);
      // An absent Container slot has no spot yet, and a blocked one (see
      // network_mode's excludes check in harvest()) has none either — both
      // count as usable on their own rather than falling into `locked`.
      var usable  = hasHost || single || !!(t.parts.container && t.parts.container.spot) ||
                    t.absent || t.blocked;
      var fixed   = t.binder === 'setting' && ALWAYS_KEYS.indexOf(t.target) >= 0;

      // 1f/PLAN_106: a value that reaches into a variable defined outside the
      // file (a .env entry, a shell export) stops being a plain string the
      // moment someone types over it. A value that instead carries a dollar
      // Compose cannot read as a working reference — a password hash, or any
      // other literal $ (dollarsNeedEscaping()) — gets its own specific
      // sentence in place of this generic one, plus the fix itself, since
      // Compose would otherwise strip it silently. Every part is checked
      // (not just the first one that matches) so a field whose host AND
      // container both carry a bad dollar reports both, rather than one
      // going unmentioned because the loop stopped early.
      var advice = t.advice.slice();
      var hashEscape = null;
      var dollarFixes = [];
      var saidInterpolates = false;
      for (var pk in t.parts) {
        if (!t.parts.hasOwnProperty(pk) || !t.parts[pk]) continue;
        var pv = t.parts[pk].value;
        var bad = dollarsNeedEscaping(pv, declared);
        if (bad) {
          advice.push(bad.reason);
          // The reason travels ON the fix, not just in advice: the page needs
          // the sentence for this exact part, and picking it back out of
          // advice by its wording would be a second copy of that wording
          // living somewhere it can silently fall out of step.
          var fix = { part: pk, to: bad.to, reason: bad.reason };
          dollarFixes.push(fix);
          // hashEscape keeps naming only the FIRST flagged part — the shape
          // the existing single one-click fix in stacks.js already reads.
          // dollarFixes carries every part, for a fix that offers all of them.
          if (!hashEscape) hashEscape = fix;
          continue;
        }
        // Said once per field, however many parts carry a reference: the
        // sentence is about the field, not about one half of it, so a port
        // with a variable on both sides would otherwise repeat it verbatim.
        // The dollar sentences above are the opposite — each names its own
        // part and its own fix, so those do repeat, deliberately.
        if (!saidInterpolates && interpolates(pv)) {
          saidInterpolates = true;
          advice.push('this value uses a variable defined outside the compose file — ' +
                       'typing over it replaces the variable with a fixed value');
        }
      }

      // A 'list' binder covers eight different compose keys, so its own value
      // is not enough to make an id unique — "networks: [web]" and
      // "depends_on: [web]" would otherwise both become "a/list/web". The same
      // problem hits port/volume/device/env/label, whose target is a container
      // port, container path or variable name — also not unique on its own.
      // The index is always appended when there is one, not just on a genuine
      // duplicate value — editing one entry to match another would otherwise
      // change an untouched sibling's id too (the edit-stability
      // docs/x-unraid-schema.md:317 asks for), and stacks.js looks a row up by
      // this exact id string in several places, so the shape must never come
      // in two forms.
      var listSpec = t.listKey && KEYS[t.listKey];
      var indexSuffix = typeof t.index === 'number' ? '#' + t.index : '';

      fields.push({
        id: serviceName + '/' + t.binder +
            (t.binder === 'list' ? '.' + t.listKey : '') + indexSuffix + '/' + t.target,
        service: serviceName,
        binder: t.binder,
        target: t.target,
        title: inferTitle(t),
        type: inferType(t),
        mode: t.mode,
        parts: t.parts,
        note: t.note,
        sensitive: t.secret,
        required: t.required,
        commentSpot: t.commentSpot,
        raw: t.raw,
        range: t.range,
        locked: t.locked || !usable,
        lockReason: t.lockReason ||
                    (!usable ? 'this has no value the form can edit' : ''),
        absent: t.absent,
        blocked: t.blocked,
        // PLAN_150 phase 4a — the two update-control fields' own resolved
        // choice, sub-choice and scope (service/stack/neither), plus enough
        // of the stack-scope value for the renderer's note to say which one
        // "Default" actually follows. Undefined on every other field, so a
        // consumer can tell a policy row apart just by checking it exists.
        policy: t.policy,
        advice: advice,
        // Set only when dollarsNeedEscaping() fired above for at least one
        // part — { part, to } names the FIRST such part and the doubled
        // string to write into it, kept for the existing one-click fix in
        // stacks.js that reads only this. Always present and null when
        // nothing fired, rather than left undefined the way declareMissing
        // below is — one shape for every field means a consumer can read it
        // without guarding for a missing property.
        hashEscape: hashEscape,
        // PLAN_106: the same information as hashEscape, but naming every
        // flagged part rather than only the first — { part, to } per entry,
        // in part order, [] when nothing fired. A field whose host AND
        // container parts both carry a bad dollar needs both fixed, which
        // hashEscape alone cannot say.
        dollarFixes: dollarFixes,
        fixed: fixed,
        // Neither name is genuinely required: a service with build: and no
        // image: is valid compose, and nothing reads container_name's value
        // (see PLAN_21). Compose's own live check catches the case that
        // really is broken, so nothing here blocks Save any more — the
        // advice pushed in harvest() explains instead.
        fixedRequired: false,
        path: t.path || null,
        testPart: t.testPart || null,
        // Set only on the x-unraid.webui field (PLAN_51 follow-up) — true
        // when the address held a "[PORT:…]" marker, read by buildForm()'s
        // post-pass below to correct the displayed port once netKind is known.
        webuiToken: !!t.webuiToken,
        // A long-form port/volume entry (spelled-out target:/source: lines)
        // vs. the short "host:container" scalar — read by choiceFor() in
        // stacks.js, since the two forms need different handling for an
        // otherwise identical 'proto' part.
        longForm: !!t.longForm,
        // Extra part names harvestLongExtras() found beyond the main boxes,
        // in file order — read by fieldHtml()'s 'mapped' branch in stacks.js
        // to build the row's 'more settings' toggle.
        longExtras: t.longExtras || [],
        listKey: t.listKey || '',
        // Carried here rather than in stacks.js, so the KEYS table stays the
        // one place that knows a key's namespace and tool — the whole point
        // of consolidating it in Phase 1.
        groupTitle: listSpec ? (listSpec.title || humanise(t.listKey)) : '',
        // t.from wins when a target sets it directly — depends_on's long-form
        // row does (see harvestDependsLong), since its reference namespace
        // ('services') belongs on the name part, not the value part a listSpec
        // would otherwise hand it.
        from: t.from || (listSpec ? (listSpec.from || '') : ''),
        tool: listSpec ? (listSpec.tool || '') : '',
        // Set only by harvestDependsLong's restart/required rows — everything
        // else defaults to a falsy fold, same as before this existed.
        fold: !!t.fold
      });
    }
    return fields;
  }

  // Mirrors harvestLeaves() for a declaration's own settings (PLAN_34 phase
  // 3b): every DECL_LEAVES key the file lacks becomes a blank, writable fold
  // field instead of simply not appearing, so external/name/internal/
  // attachable can be created rather than only ever edited when the file
  // already has them. Two keys are deliberately left out —
  // driver (DECL_PRIMARY) is the row's own value box, not a fold entry, and
  // ipam is a map rather than a scalar, so a blank writable box for it would
  // misrepresent what a bare `ipam:` could hold; it stays the locked,
  // read-only row it already is. `path` is a single segment (a declaration's
  // leaves sit one level deep, unlike healthcheck's dotted ones), and is what
  // setPart() reads to route the eventual write through addDeclNested().
  //
  // `blockMap` is null for a bare declaration ("backend:" with nothing after
  // it) — still a complete, valid declaration, so every leaf below driver is
  // offered blank exactly as it would be for one already holding settings.
  function harvestDeclLeaves(out, kind, name, blockMap) {
    var leaves = DECL_LEAVES[kind] || {};
    var primaryKey = DECL_PRIMARY[kind];
    var pairs = blockMap && blockMap.kind === 'map' ? blockMap.pairs : {};
    for (var leafKey in leaves) {
      if (!leaves.hasOwnProperty(leafKey)) continue;
      if (leafKey === primaryKey || leafKey === 'ipam') continue;
      // Networks/volumes: this only ever runs for an ABSENT key (present ones
      // are skipped just below, already covered by harvestBlock's walk), and
      // an absent external has nothing to take over — the row's own box
      // already offers it via EXTERNAL_CHOICE — so skipping it here
      // unconditionally cannot hide a setting the fold alone would show.
      if (leafKey === 'external' && DECL_EXTERNAL_ROW[kind]) continue;
      if (pairs[leafKey]) continue;   // present — harvestBlock's walk already covers it
      out.push(target('declared', kind + '.' + name + '.' + leafKey, {
        parts: { value: part('', null) }, range: null, absent: true, path: [leafKey]
      }));
    }
  }

  /* ---- the file's own declarations: networks, volumes, secrets, configs -- */

  // A top-level declaration is a name with a map of settings under it — the
  // same shape fieldsFor() builds for a service, but there is no service to
  // hang it off, so this is a small parallel path rather than a detour
  // through fieldsFor (which is tied to one service's field ids, fixed
  // Container keys and list-key suffixes that a declaration has none of).
  //
  // Range choice: the row's range is deliberately only the declaration's OWN
  // name line ({leadStart, start+1}), not the whole pair down to `p.end` —
  // the fold's children live on the lines below and need their own ranges,
  // and buildIndex()/fieldAtLine() map one line to exactly one field, so the
  // row and its fold must never both claim the same span.
  function declaredFields(doc, lines) {
    var fields = [];
    var kinds = ['networks', 'volumes', 'secrets', 'configs'];

    for (var ki = 0; ki < kinds.length; ki++) {
      var kind = kinds[ki];
      var block = doc.root.pairs[kind];
      if (!block || !block.value || block.value.kind !== 'map') continue;

      for (var ni = 0; ni < block.value.keys.length; ni++) {
        var name = block.value.keys[ni];
        var pair = block.value.pairs[name];
        var primaryKey  = DECL_PRIMARY[kind];
        var primaryPair = pair.value && pair.value.kind === 'map' ? pair.value.pairs[primaryKey] : null;
        var primaryNode = primaryPair && primaryPair.value && primaryPair.value.kind === 'scalar'
                           ? primaryPair.value : null;

        // Networks/volumes: the row's one box takes external over too, but
        // only when it can actually represent it — a scalar. The deprecated
        // long form (`external: {name: foo}`) parses to a map and is left
        // exactly as it behaves today: folded leaf, driver box on the row.
        var externalPair = DECL_EXTERNAL_ROW[kind] && pair.value && pair.value.kind === 'map'
                            ? pair.value.pairs['external'] : null;
        var externalNode = externalPair && externalPair.value && externalPair.value.kind === 'scalar'
                            ? externalPair.value : null;

        // The row itself. A present value that is not a map — a flow map, an
        // anchor, an alias, a tag — parses to an 'opaque' node, the same shape
        // settingTarget() and harvestList() already lock via lockReason(); this
        // was the one path that never called it, so `hft: {name: br0.2,
        // external: true}` rendered as an ordinary row with an empty box —
        // indistinguishable from a bare `backend:`, while the file said
        // something. Lock it and show its own raw text instead. A null value
        // (a bare declaration with nothing after the colon) is untouched by
        // this: that is the normal, still-editable case Phase 1 depends on.
        var declOpaque = pair.value && pair.value.kind !== 'map';
        var rowTarget = declOpaque
          ? lockedTarget('declared', kind + '.' + name,
              { start: pair.leadStart, end: pair.start + 1 },
              lockReason(pair.value.reason), pair.value.raw)
          : target('declared', kind + '.' + name, {
              parts: {
                name: part(name, keySpot(pair)),
                // A scalar external overrides what the box shows, but never
                // where it points — the spot stays the driver's (or null,
                // when there is none), since setPart()'s declaration branch
                // resolves this case by key, not by writing through a spot.
                value: externalNode
                  ? part(/^(true|yes|on)$/i.test(String(externalNode.value).trim()) ? EXTERNAL_CHOICE
                           : (primaryNode ? primaryNode.value : ''),
                         primaryNode ? scalarSpot(primaryNode) : null)
                  : (primaryNode ? part(primaryNode.value, scalarSpot(primaryNode)) : part('', null))
              },
              range: { start: pair.leadStart, end: pair.start + 1 },
              comment: primaryNode ? readComment(primaryNode.comment) : undefined,
              commentSpot: primaryNode ? commentSpot(primaryNode, lines) : null
            });
        // lockedTarget() carries no name part, and a locked row does not render
        // the declaration's name — fieldHtml's locked branch short-circuits the
        // declared one, so nothing draws the name or its rename pencil. The ×
        // still draws though (showKill covers every declared row, locked or
        // not), and its handler reads f.parts.name.value unguarded to know
        // which declaration to remove. Without a name part, removing a locked
        // declaration throws and takes the whole page with it.
        if (declOpaque) rowTarget.parts.name = part(name, keySpot(pair));

        fields.push({
          id: '/declared/' + rowTarget.target,
          service: '', binder: rowTarget.binder, target: rowTarget.target,
          // A network's name is a proper noun (see inferTitle's own copy of
          // this reasoning for the service-row side of the same name) —
          // Unraid's VLAN names all carry a dot, so humanising this one
          // splits "br0.2" into "Br0 2" on every declaration row there is.
          title: kind === 'networks' ? name : humanise(name), type: 'text', mode: rowTarget.mode,
          parts: rowTarget.parts, note: rowTarget.note,
          sensitive: rowTarget.secret, required: rowTarget.required,
          commentSpot: rowTarget.commentSpot, raw: rowTarget.raw, range: rowTarget.range,
          locked: rowTarget.locked, lockReason: rowTarget.lockReason,
          absent: rowTarget.absent, blocked: rowTarget.blocked, advice: rowTarget.advice,
          fixed: false, fixedRequired: false, listKey: '',
          groupTitle: '', from: '', tool: '',
          declKind: kind, fold: false
        });

        // Everything else on the declaration, in the fold. Same shape as
        // healthcheck:, so harvestBlock does the walk — just pointed at
        // DECL_LEAVES under the kind, rather than LEAVES under the target.
        // An opaque value (flow map, anchor, alias) has no fold at all — Fix
        // 1 already locks the row entirely. A null value (a bare declaration
        // with nothing after the colon) is different: it is still a fully
        // editable, valid declaration, so harvestDeclLeaves() below must run
        // for it too — only harvestBlock's present-children walk needs an
        // actual map to walk.
        if (declOpaque) continue;

        var titleTable = DECL_LEAVES[kind] || {};
        var raw = [];
        if (pair.value && pair.value.kind === 'map') {
          harvestBlock(raw, kind + '.' + name, pair, lines, DECL_LEAVES, kind);
        }
        harvestDeclLeaves(raw, kind, name, pair.value);

        for (var ri = 0; ri < raw.length; ri++) {
          var t = raw[ri];
          var childKey = t.target.slice((kind + '.' + name + '.').length);
          if (childKey === primaryKey) continue;   // already the row's own value box
          // A scalar external is folded into that same box (as EXTERNAL_CHOICE)
          // whether true or false — externalNode is only set when it could be,
          // so this cannot skip the map/anchor/alias form the row can't show.
          if (childKey === 'external' && externalNode) continue;

          fields.push({
            id: '/declared/' + t.target,
            service: '', binder: 'declared', target: t.target,
            title: titleTable[childKey] || humanise(childKey),
            type: inferType(t), mode: t.mode, parts: t.parts, note: t.note,
            sensitive: t.secret, required: t.required, commentSpot: t.commentSpot,
            raw: t.raw, range: t.range, locked: t.locked, lockReason: t.lockReason,
            absent: t.absent, blocked: t.blocked, advice: t.advice,
            fixed: false, fixedRequired: false, listKey: '',
            groupTitle: '', from: '', tool: '',
            // path/declName are read by setPart() to route a create through
            // addDeclNested() — only ever set on a field harvestDeclLeaves()
            // built, since an already-present leaf writes back through its
            // own spot the ordinary way.
            path: t.path || null, declName: name,
            declKind: kind, fold: true
          });
        }
      }
    }
    return fields;
  }

  // The driver behind one network name, for working out a service's network
  // kind (see the buildForm post-pass below). A network this file declares
  // itself always wins — its own driver line is the truth regardless of what
  // this server happens to be running today. EXTERNAL_CHOICE means the
  // declaration only says "this exists elsewhere", so it tells us nothing and
  // falls through to what the server actually reports. Returns null, not '',
  // when nothing resolves it at all, so the caller can tell "definitely not
  // macvlan/ipvlan" from "no idea".
  function resolveNetDriver(out, name, netDrivers) {
    // A declared block's own fields carry no .service, so they all sit under
    // the '' key of fieldsByService — a much shorter list to scan than every
    // field in the file, which is what this used to walk once per attached
    // network per service.
    var declFields = (out.fieldsByService && out.fieldsByService['']) || out.fields;
    for (var i = 0; i < declFields.length; i++) {
      var f = declFields[i];
      if (f.binder === 'declared' && f.declKind === 'networks' && f.target === 'networks.' + name) {
        var v = f.parts.value ? f.parts.value.value : '';
        if (v !== EXTERNAL_CHOICE) return v || '';
        break;
      }
    }
    if (netDrivers && netDrivers.hasOwnProperty(name)) return netDrivers[name];
    return null;
  }

  // The "[PORT:nnn]" marker a webui address can carry in place of a literal
  // port, e.g. the "80" in "http://[IP]:[PORT:80]/". This is the SAME
  // expression ca-convert.js's reorderPortsForWebUI() uses to read the same
  // marker — kept identical by comment rather than shared code, since each
  // file runs in its own IIFE scope. Held as one constant rather than
  // written inline twice, so webuiPortToken() and splitWebuiPort() below
  // (PLAN_51) can never drift apart.
  var WEBUI_PORT_TOKEN_RE = /\[PORT:([^\]]*)\]/i;

  // The token's own value as text, e.g. "80" out of "[PORT:80]". Returns ''
  // rather than a number: every caller only ever compares this against other
  // port keys as text.
  function webuiPortToken(webui) {
    var m = WEBUI_PORT_TOKEN_RE.exec(String(webui || ''));
    return m ? m[1].trim() : '';
  }

  // Splits a webui address into the port substring and what surrounds it, so
  // the Web page port field (PLAN_51) can rewrite just the port and leave the
  // scheme, host and any path untouched — the same pre/value/post shape
  // splitPortShort() uses for a port row's own host/container halves. Every
  // shape seen in a real file:
  //
  //   http://[IP]:[PORT:8181]/     -> pre "http://[IP]:"        value "8181" post "/"
  //   http://[IP]:80/              -> pre "http://[IP]:"        value "80"   post "/"
  //   http://192.168.1.50:5000   -> pre "http://192.168.1.50:" value "5000" post ""
  //   http://[IP]/admin            -> pre "http://[IP]:"        value ""     post "/admin"
  //
  // The whole "[PORT:…]" token counts as the port when one is there — writing
  // over it is what turns a guessed address into a literal one, for good.
  // Failing that, the port is whatever sits after the LAST colon inside the
  // authority (after the scheme's own "://" and before any path) — a scheme
  // colon or one inside a hostname never qualifies, since neither is where a
  // port could be written. No colon at all means no port yet: pre ends with
  // one ready for a value, and post is everything from the authority's end
  // onward (the path, if any).
  function splitWebuiPort(text) {
    var s = String(text || '');
    var scheme = /^[a-zA-Z][a-zA-Z0-9+.-]*:\/\//.exec(s);
    var afterScheme = scheme ? scheme[0].length : 0;
    var slash = s.indexOf('/', afterScheme);
    var authorityEnd = slash < 0 ? s.length : slash;

    // webuiPortToken() itself only answers "what is the value", not "where is
    // it" — this needs both, so the token is located again here rather than
    // returned from there. Located ahead of the plain-colon branch below:
    // "[PORT:80]" holds a colon of its own that is not the one to split on.
    var tokenValue = webuiPortToken(s);
    if (tokenValue !== '') {
      var token = WEBUI_PORT_TOKEN_RE.exec(s);
      if (token.index >= afterScheme && token.index < authorityEnd) {
        return { pre: s.slice(0, token.index), value: tokenValue,
                  post: s.slice(token.index + token[0].length), token: true };
      }
    }

    var colon = s.lastIndexOf(':', authorityEnd - 1);
    if (colon >= afterScheme) {
      return { pre: s.slice(0, colon + 1), value: s.slice(colon + 1, authorityEnd),
                post: s.slice(authorityEnd), token: false };
    }

    return { pre: s.slice(0, authorityEnd) + ':', value: '', post: s.slice(authorityEnd), token: false };
  }

  // The one thing inside x-unraid the form can edit (PLAN_51) — a single
  // named exception, not a general x-unraid renderer. The port lives inside
  // the web address as a substring, so it uses the same part() shape a port
  // row's own halves do: one part rebuilds the whole scalar around the piece
  // it owns.
  //
  // No `path` on this target, on purpose — setPart()'s f.path branches
  // delete the whole key when the box is cleared and create a bare scalar
  // when it is filled in, and both are wrong for a single port inside an
  // address. setPart() recognises this field by its target string instead
  // and handles both the write and the from-nothing create itself.
  function harvestWebui(serviceMap, lines) {
    var xu = serviceMap.pairs['x-unraid'];
    var xmap = xu && xu.value && xu.value.kind === 'map' ? xu.value : null;
    var wu = xmap ? xmap.pairs['webui'] : null;
    var scalar = wu && wu.value && wu.value.kind === 'scalar' ? wu.value : null;

    if (!scalar) {
      // No x-unraid block, no webui key, or one written in a shape this
      // parser cannot read as plain text — renders as an empty, writable
      // box, the same as an absent Container row (`absent: true` is what
      // fieldsFor() reads to count a spotless part as usable rather than
      // locked; `creatable` on the part itself is boxHtml()'s own,
      // independent read of the same fact). Writing it has to build the
      // whole address from scratch, not a bare scalar, so setPart() routes
      // this field by its target string rather than through the ordinary
      // absent-Container path that would otherwise do that.
      return target('setting', 'x-unraid.webui', {
        parts: { value: part('', null, '', '', true) },
        absent: true
      });
    }

    var bits = splitWebuiPort(scalar.value);
    var wt = target('setting', 'x-unraid.webui', {
      parts: { value: part(bits.value, scalarSpot(scalar), bits.pre, bits.post) },
      range: { start: wu.leadStart, end: wu.end },
      comment: readComment(scalar.comment),
      commentSpot: commentSpot(scalar, lines)
    });
    // Recorded here rather than re-parsed later: buildForm()'s post-pass needs
    // to know whether the displayed number came from a "[PORT:…]" marker
    // (measured-unreliable — see the pass below) or is a literal the address
    // already carried, and the displayed value alone cannot tell those apart.
    wt.webuiToken = !!bits.token;
    return wt;
  }

  // x-unraid.expose (PLAN_176) — the Nginx Proxy Manager / Pi-hole block a
  // domain name asks for. Every leaf offered whether or not the file has
  // one, the same promise LEAVES makes for healthcheck/deploy — but this
  // cannot be a LEAVES entry itself, because those are read as a direct
  // child of the service (serviceMap.pairs[blockKey]) and expose sits two
  // levels down, inside x-unraid. Modelled on harvestBlock()'s own walk,
  // rooted at x-unraid.expose instead. Each leaf's `path` is
  // ['x-unraid', 'expose', <key>] — the same depth-3 shape update.mode and
  // update.delay already write through addNested()/removeKey(), so no
  // change to either was needed to read or write these.
  // Titles and boolean-ness for these six live in inferTitle()/inferType()
  // (named explicitly by target, the same way x-unraid.webui and
  // x-unraid.update.* are) — this table only drives which keys are walked.
  // http2 is the one switch here with three states (absent, true, false): absent
  // means "leave Proxy Manager's own setting", so setPart() writes it
  // explicitly both ways and never removes the key on 'true'.
  var EXPOSE_LEAVES = ['domain', 'certificate', 'websockets', 'http2', 'dns', 'enabled'];

  function harvestExpose(serviceMap, lines) {
    var out = [];
    var xu = serviceMap.pairs['x-unraid'];
    var xmap = xu && xu.value && xu.value.kind === 'map' ? xu.value : null;
    var exPair = xmap ? xmap.pairs['expose'] : null;
    // A present but non-map expose (sealed, or a bare key) is left alone —
    // the same rule harvestLeaves() follows for a block key it cannot read:
    // saying nothing here leaves it to the Advanced catch-all rather than
    // offering a "create" box into something this cannot safely edit.
    if (exPair && exPair.value && exPair.value.kind !== 'map') return out;
    var exMap = exPair && exPair.value && exPair.value.kind === 'map' ? exPair.value : null;

    for (var ki = 0; ki < EXPOSE_LEAVES.length; ki++) {
      var key = EXPOSE_LEAVES[ki];
      var pair = exMap ? exMap.pairs[key] : null;
      var fullTarget = 'x-unraid.expose.' + key;
      var fullPath = ['x-unraid', 'expose', key];
      var t;

      if (pair && pair.value && pair.value.kind === 'scalar') {
        t = settingTarget(pair, fullTarget, lines);
        t.path = fullPath;
      } else if (!pair) {
        t = target('setting', fullTarget, {
          parts: { value: part('', null) }, range: null, absent: true, path: fullPath
        });
      } else {
        continue;   // present but not a plain scalar — left alone, as above
      }

      out.push(t);
    }
    return out;
  }

  /* =====================================================================
   * PLAN_150 phase 4a — the two per-container update-policy fields (When,
   * Notify me). Two named exceptions, like harvestWebui() above: both read
   * a value nested inside x-unraid, and setPart() recognises each by its
   * exact target string rather than through the ordinary path-based leaf
   * write, because "Default" means something more than a blank box here —
   * it removes a key, and it may also have to drop a delay: 0 this same
   * control wrote for Immediate. See setPart()'s own comment beside the two
   * branches for the write side.
   * ===================================================================== */

  // 'off' and 'notify' are the schema's older spelling of 'manual' (see
  // schema/x-unraid.schema.json) — both read as the one word this control
  // ever writes back. Anything else is not a word this control knows, and is
  // left for the caller's own "unreadable" handling rather than guessed at.
  function updateModeWord(raw) {
    if (raw === 'manual' || raw === 'off' || raw === 'notify') return 'manual';
    if (raw === 'auto') return 'auto';
    return null;
  }

  // A notify: line's own scalar — whether that is the whole key (the older
  // boolean spelling) or one event inside the object form — is a real
  // boolean either way, so only the two literal words count: a quoted
  // "true" or a number is exactly the kind of thing a person typed on
  // purpose and this must not silently reinterpret.
  function updateNotifyWord(raw) {
    if (raw === 'true') return true;
    if (raw === 'false') return false;
    return null;
  }

  // The three events PLAN_154 split notify: into, in the order the schema
  // and every writer (this file's addNested/insertChild path, and
  // merge-suggest.js's own CM.addRootNested calls) list them.
  var NOTIFY_EVENTS = ['found', 'installed', 'failed'];

  // Reads x-unraid.update.notify wherever it appears, whichever shape it is
  // written in: a bare boolean is the older spelling, kept for good, and
  // sets all three events to that one value; the object form sets each
  // independently, an event it leaves out reading as null — "no opinion",
  // which for a service means Default and for the stack block means the
  // stack itself is not the one to ask. Returns {found, installed, failed}
  // (each true/false/null), `pairs` (the object form's own child pairs,
  // present only when notify: really is a map — the write side uses this to
  // find an existing line to edit), `unreadable` (per event, for a map entry
  // that is neither true nor false) and `blockUnreadable` for a notify: this
  // cannot read at all — an unrecognised scalar word, a list, an anchor —
  // in which case every event reads as unreadable together, since there is
  // no safe way to guess what any one of them was supposed to mean.
  function readNotifyBlock(notifyPair) {
    var out = { found: null, installed: null, failed: null, pairs: null,
                unreadable: null, blockUnreadable: null };
    if (!notifyPair || !notifyPair.value) return out;

    if (notifyPair.value.kind === 'scalar') {
      var word = updateNotifyWord(notifyPair.value.value);
      if (word === null) { out.blockUnreadable = { raw: notifyPair.value.value }; return out; }
      out.found = out.installed = out.failed = word;
      return out;
    }

    if (notifyPair.value.kind === 'map') {
      out.pairs = {};
      out.unreadable = {};
      NOTIFY_EVENTS.forEach(function (ev) {
        var p = notifyPair.value.pairs[ev] || null;
        out.pairs[ev] = p;
        if (!p) return;
        var raw = scalarWordOf(p);
        var word = raw === null ? null : updateNotifyWord(raw);
        if (word === null) { out.unreadable[ev] = { raw: raw || '' }; return; }
        out[ev] = word;
      });
      return out;
    }

    out.blockUnreadable = { raw: '' };   // a list, alias or other shape this cannot read
    return out;
  }

  // The three pairs (or null) an x-unraid.update: block holds, at whichever
  // scope `xmap` (the x-unraid map itself) belongs to — service or stack.
  // Returns nulls throughout when there is no x-unraid map, no update: key,
  // or update: is not a plain map (sealed, anchored, a scalar) — the caller
  // then reads that scope as having nothing to say, exactly as an absent
  // block would, and setPart()'s own guards are what actually stop a write
  // reaching inside something this could not read.
  function updateBlockPairs(xmap) {
    var upd = xmap ? xmap.pairs['update'] : null;
    var updMap = upd && upd.value && upd.value.kind === 'map' ? upd.value : null;
    return {
      mode:   updMap ? (updMap.pairs['mode']   || null) : null,
      notify: updMap ? (updMap.pairs['notify'] || null) : null,
      delay:  updMap ? (updMap.pairs['delay']  || null) : null
    };
  }

  function scalarWordOf(pair) {
    return pair && pair.value && pair.value.kind === 'scalar' ? pair.value.value : null;
  }

  // The stack-level x-unraid.update block, read once per buildForm() call
  // (see its own comment) rather than once per service — every service's
  // "Default" note needs to know it, but nothing here is service-specific.
  // `delay`/`auto` are only meaningful when `mode` is 'auto'; a delay this
  // parser cannot read as a plain whole number is treated as not stated,
  // the same as one that is genuinely absent — the note then falls back to
  // naming the server's own delay instead, which is the honest answer when
  // this one cannot be read.
  function readStackUpdatePolicy(doc) {
    var xu = doc.root && doc.root.kind === 'map' ? doc.root.pairs['x-unraid'] : null;
    var xmap = xu && xu.value && xu.value.kind === 'map' ? xu.value : null;
    var pairs = updateBlockPairs(xmap);

    var mode = updateModeWord(scalarWordOf(pairs.mode));
    var delayRaw = scalarWordOf(pairs.delay);
    var delay = (mode === 'auto' && delayRaw !== null && /^\d+$/.test(delayRaw)) ? Number(delayRaw) : null;

    return {
      mode: mode,                                        // 'manual' | 'auto' | null
      auto: mode === 'auto' ? (delay === 0 ? 'immediate' : 'delayed') : null,
      delay: delay,
      notify: readNotifyBlock(pairs.notify)               // {found, installed, failed}, each true/false/null
    };
  }

  // Builds the two per-service update-policy targets — mode ("When") and
  // notify ("Notify me"). `stackPolicy` is readStackUpdatePolicy()'s result
  // for the whole file, read once in buildForm() and threaded down through
  // fieldsFor()/harvest() rather than re-read per field.
  //
  // Each target carries a `policy` property (not a standard target field —
  // read off the pair copied into fields.push() in fieldsFor()) with enough
  // for the renderer to draw the row and write its note without re-parsing:
  // `choice` is what the row's own radio shows ('default' whenever the
  // service itself sets nothing readable, whatever the stack says);
  // `scope` says where that choice's *meaning* actually comes from —
  // 'service', 'stack', or null when neither says anything and the server
  // setting is what is really in force; `stackChoice` carries the stack
  // block's own word regardless, since a "Default" row still has to say
  // "follows this stack's setting" rather than lie about following the
  // server. `auto`/`delay` (mode only) are set only once `choice` (or, for
  // the Default+stack case, `stackChoice`) is 'auto' — see harvestUpdatePolicy's
  // per-field comments below for exactly which scope they read.
  //
  // No `path` on either target, on purpose — the same reason harvestWebui()
  // gives: setPart()'s ordinary create/clear-a-leaf branches are wrong for
  // both of these (Default removes a key AND may drop a delay: 0 this
  // control itself wrote; Immediate writes two keys together), so both are
  // recognised and written by their exact target string instead.
  function harvestUpdatePolicy(serviceMap, lines, stackPolicy) {
    stackPolicy = stackPolicy || { mode: null, auto: null, delay: null,
                                    notify: { found: null, installed: null, failed: null } };

    var xu = serviceMap.pairs['x-unraid'];
    var xmap = xu && xu.value && xu.value.kind === 'map' ? xu.value : null;
    var pairs = updateBlockPairs(xmap);

    /* ---- mode ("When") -------------------------------------------------- */

    var modeRaw = scalarWordOf(pairs.mode);
    var modeRecognised = modeRaw === null ? null : updateModeWord(modeRaw);
    // A mode: line that is a plain, readable scalar but not one of the words
    // the schema knows is something somebody typed on purpose (CLAUDE.md
    // rule 2) — never silently overwritten by a tick this control never asked
    // them to confirm. `choice` still resolves as though it were absent (the
    // same fallback an unrecognised value gets server-side, in
    // staxx_update_policy()), but this is carried alongside it so the
    // renderer can say what is really there, and setPart() refuses every
    // write to this field while it is set.
    var modeUnreadable = (modeRaw !== null && modeRecognised === null) ? { raw: modeRaw } : null;

    var ownDelayRaw = scalarWordOf(pairs.delay);
    var ownDelay = (ownDelayRaw !== null && /^\d+$/.test(ownDelayRaw)) ? Number(ownDelayRaw) : null;

    // Whether the SERVICE's own block declares anything at all. The
    // resolution rule is that the first scope declaring any of the three
    // keys answers for all three, filling what it leaves unsaid from the
    // server-wide setting rather than from the stack. So a service that
    // states only `notify` has already taken the stack out of the picture
    // for mode and delay too — a Default row that then said "follows this
    // stack's setting" would be naming a value nothing actually uses.
    var ownNotify = readNotifyBlock(pairs.notify);
    var serviceSpeaks = modeRecognised !== null ||
                        ownNotify.found !== null || ownNotify.installed !== null || ownNotify.failed !== null ||
                        (scalarWordOf(pairs.delay) !== null && /^\d+$/.test(scalarWordOf(pairs.delay)));

    var modeChoice, modeScope, modeAuto, modeDelay;
    if (modeRecognised) {
      modeChoice = modeRecognised;
      modeScope = 'service';
      modeAuto = modeRecognised === 'auto' ? (ownDelay === 0 ? 'immediate' : 'delayed') : null;
      modeDelay = modeRecognised === 'auto' ? ownDelay : null;
    } else {
      modeChoice = 'default';
      modeScope = (!serviceSpeaks && stackPolicy.mode) ? 'stack' : null;
      modeAuto = null;
      modeDelay = null;
    }

    // A spot only when the service's own line is a recognised word — an
    // absent key, a sealed one, and an unrecognised word are all rendered
    // the same creatable-but-empty way harvestWebui() renders "nothing to
    // read here yet", and it is setPart()'s own guards (the duplicate-key
    // refusal insertChild already carries, and the explicit unreadable
    // check below) that keep a write from ever reaching a shape this cannot
    // safely change.
    var modeSpot = modeRecognised ? scalarSpot(pairs.mode.value) : null;
    var modeTarget = target('policy', 'x-unraid.update.mode', {
      parts: { value: part(modeRaw || '', modeSpot) },
      range: pairs.mode ? { start: pairs.mode.leadStart, end: pairs.mode.end } : null,
      comment: modeSpot ? readComment(pairs.mode.value.comment) : undefined,
      commentSpot: modeSpot ? commentSpot(pairs.mode.value, lines) : null,
      absent: !modeSpot
    });
    modeTarget.policy = {
      field: 'mode',
      choice: modeChoice,
      scope: modeScope,
      auto: modeAuto,
      delay: modeDelay,
      stackChoice: stackPolicy.mode,
      unreadable: modeUnreadable
    };

    /* ---- notify (one two-state switch per event, all three written
     * together — PLAN_155, superseding PLAN_154's three Default/On/Off
     * rows) --------------------------------------------------------------
     * One target for the whole block rather than one per event: the UI now
     * shows a single row of three on/off switches and writes all three at
     * once, so there is nothing left for a per-event target string to
     * address separately. `hasOwn` is true the moment the service states
     * ANY event itself — that is what turns the row from "showing what the
     * server/stack currently say" into "showing (and only ever writing)
     * this container's own answers", per Adrian's ruling.
     */

    var notifyEvents = {}, notifyHasOwn = false,
        notifyBlockUnreadable = ownNotify.blockUnreadable || null;

    // One event this parser cannot read (a map entry that is neither true
    // nor false) makes the whole row unreadable, not just that switch — a
    // row of three two-state switches has no way to draw "the other two are
    // fine, this one is a mystery word" without guessing at what a flip of
    // one of the readable two should do to the one that is not.
    NOTIFY_EVENTS.forEach(function (ev) {
      if (ownNotify.unreadable && ownNotify.unreadable[ev]) notifyBlockUnreadable = notifyBlockUnreadable || ownNotify.unreadable[ev];
    });

    NOTIFY_EVENTS.forEach(function (ev) {
      var recognised = ownNotify[ev];              // true | false | null

      var choice, scope;
      if (recognised !== null) {
        choice = recognised ? 'yes' : 'no';
        scope = 'service';
        notifyHasOwn = true;
      } else {
        choice = 'default';
        scope = (!serviceSpeaks && stackPolicy.notify && stackPolicy.notify[ev] !== null) ? 'stack' : null;
      }

      notifyEvents[ev] = {
        choice: choice,
        scope: scope,
        stackChoice: stackPolicy.notify ? stackPolicy.notify[ev] : null
      };
    });

    var notifyTarget = target('policy', 'x-unraid.update.notify', {
      // A part is required for setPart()'s own early "nothing to write
      // through" guard (see its comment beside `if (!p) return false;`) —
      // this field's real value lives in `.policy.events` below, never in
      // `.parts.value`, so an empty placeholder with no spot is enough.
      parts: { value: part('', null) },
      range: pairs.notify ? { start: pairs.notify.leadStart, end: pairs.notify.end } : null,
      // Always true, whether or not the file has a notify: line — the same
      // "no ordinary spot to lock onto" meaning modeTarget's own absent
      // carries for an unreadable value, not "no line in the file" (this
      // field is never routed through the generic value-spot path
      // fieldsFor() otherwise uses to decide `usable`/`locked`; without
      // this, a service with its own notify: object read as locked the
      // moment it existed, since neither part here ever carries a spot).
      absent: true
    });
    notifyTarget.policy = {
      field: 'notify',
      hasOwn: notifyHasOwn,
      unreadable: notifyBlockUnreadable,
      events: notifyEvents
    };

    return [modeTarget, notifyTarget];
  }

  // knownVarNames(doc, envNames) -> {NAME: true, ...}
  //
  // PLAN_106: the set dollarsNeedEscaping() treats as genuinely resolvable —
  // built once per parse, not per field. compose-model.js has no filesystem
  // access, so it can read the file's own top-level `variables:` block
  // itself but cannot read an env_file's contents; a caller that has (e.g.
  // stacks.js, which already loads env files for its own envKeys() check)
  // passes those names in as `envNames` and they are folded in here.
  function knownVarNames(doc, envNames) {
    var out = {};
    var vp = doc.root && doc.root.pairs && doc.root.pairs['variables'];
    if (vp && vp.value && vp.value.kind === 'map') {
      for (var i = 0; i < vp.value.keys.length; i++) out[vp.value.keys[i]] = true;
    }
    if (envNames) {
      for (var j = 0; j < envNames.length; j++) out[envNames[j]] = true;
    }
    return out;
  }

  // netDrivers: name -> driver for this server's own docker networks, from
  // stacks.js's netDrivers() — null/omitted means "not answered yet", which
  // this treats exactly like "no networks", so every one of the ~25 existing
  // callers (and tests/yaml_roundtrip.js) that omit it keep seeing bridge
  // everywhere, unchanged. envNames: optional list of names an env_file
  // supplies, folded into dollarsNeedEscaping()'s declared set — see
  // knownVarNames() above.
  function buildForm(doc, netDrivers, envNames) {
    // `declared` is seeded here rather than where it is filled in, because both
    // early returns below happen first — a caller reading declared.networks on
    // an unreadable file must find an empty list, not undefined.
    var out = { stack: {}, services: [], fields: [], warnings: [], sealed: doc.sealed, ok: true,
                declared: { networks: [], volumes: [], secrets: [], configs: [], services: [] },
                includes: [] };

    if (!doc.root || doc.root.kind !== 'map') {
      out.ok = false;
      out.warnings.push({
        line: 0,
        message: 'This file is written in a way the form cannot read (' +
                 lockReason(doc.root ? doc.root.reason : 'unparsable') +
                 '). Use the Compose view to edit it.'
      });
      return out;
    }

    var xs = doc.root.pairs['x-unraid'];
    out.stack = xs && xs.value ? flatOf(xs.value) : {};

    // Built once per parse, not once per field — see knownVarNames() above.
    var dollarDeclared = knownVarNames(doc, envNames);

    // Top-level include: — read before the no-services return below, since an
    // include-only file (PLAN_20's measured case) is exactly what that branch
    // covers. A list entry written as a map ("- path: other.yaml") is skipped
    // rather than guessed at, same as fileRefs() treats the same shape.
    var incPair = doc.root.pairs['include'];
    if (incPair && incPair.value) {
      if (incPair.value.kind === 'scalar') {
        out.includes.push({ file: incPair.value.value, line: incPair.value.line });
      } else if (incPair.value.kind === 'seq') {
        for (var ii = 0; ii < incPair.value.items.length; ii++) {
          var incItem = incPair.value.items[ii].value;
          if (incItem && incItem.kind === 'scalar') {
            out.includes.push({ file: incItem.value, line: incItem.line });
          }
        }
      }
    }

    var svc = servicesMapOf(doc);
    if (!svc) {
      out.warnings.push({ line: 0, message: 'This file lists no services.' });
      return out;
    }

    // PLAN_150 phase 4a — read once, not once per service: every service's
    // "Default" state may mean "follows this stack's own x-unraid.update
    // block" rather than "follows the server setting", and only the root
    // knows which.
    var stackPolicy = readStackUpdatePolicy(doc);

    // The top-level blocks are a namespace of names declared once and
    // referenced by services — read one level deep, no recursion. A name
    // with a null value (declared, nothing under it) still counts, because
    // .keys lists it regardless of what its value turned out to be.
    out.declared.services = svc.keys.slice();
    var declKinds = ['networks', 'volumes', 'secrets', 'configs'];
    for (var dk = 0; dk < declKinds.length; dk++) {
      var dp = doc.root.pairs[declKinds[dk]];
      if (dp && dp.value && dp.value.kind === 'map') out.declared[declKinds[dk]] = dp.value.keys.slice();
    }

    for (var i = 0; i < svc.keys.length; i++) {
      var name = svc.keys[i];
      var p = svc.pairs[name];
      if (!p.value || p.value.kind !== 'map') {
        out.services.push({
          name: name, display: 'basic',
          range: { start: p.leadStart, end: p.end },
          shared: false, count: 0, readable: false,
          note: 'This service is written in a way the form cannot read (' +
                lockReason(p.value ? p.value.reason : 'unparsable') + ').'
        });
        continue;
      }

      var meta = p.value.pairs['x-unraid'];
      var mx = meta && meta.value ? flatOf(meta.value) : {};

      // A service built on an anchor honestly has fewer fields than it looks
      // like it should, because the shared block is sealed. Saying so turns a
      // confusing gap into an explanation.
      var shared = false;
      for (var k = 0; k < p.value.keys.length; k++) {
        var vv = p.value.pairs[p.value.keys[k]].value;
        if (vv && vv.kind === 'opaque' && (vv.reason === 'merge' || vv.reason === 'alias')) shared = true;
      }

      var fields = fieldsFor(name, p.value, doc.lines, dollarDeclared, stackPolicy);
      out.fields = out.fields.concat(fields);
      out.services.push({
        name: name,
        overview: mx.overview || '',
        icon: mx.icon || '',
        display: mx.display === 'advanced' ? 'advanced' : 'basic',
        range: { start: p.leadStart, end: p.end },
        shared: shared,
        count: fields.length,
        readable: true,
        note: shared
          ? 'Some of this service’s settings come from a shared block higher up ' +
            'the file and can’t be edited here.'
          : ''
      });
    }

    // The Stack section: the file's own networks/volumes/secrets/configs,
    // appended after every service's fields. Order in the array does not
    // matter — data-row is an index into it — so appending leaves every
    // existing field's index untouched.
    out.fields = out.fields.concat(declaredFields(doc, doc.lines));

    // Two lookups built once the field list is final (nothing below this
    // point adds a field, only edits ones already here) — everything past
    // here that used to re-scan out.fields per service or per row now reads
    // off these instead. Keyed by names straight out of the compose file, so
    // Object.create(null) rather than {} — a service or network called
    // "constructor" must not read back as a field belonging to Object.prototype.
    var fieldsByService = Object.create(null);
    for (var mi = 0; mi < out.fields.length; mi++) {
      var mf0 = out.fields[mi];
      var msvc = mf0.service || '';
      if (!fieldsByService[msvc]) fieldsByService[msvc] = [];
      fieldsByService[msvc].push(mf0);
    }
    out.fieldsByService = fieldsByService;
    out.fieldIndex = Object.create(null);
    for (var mj = 0; mj < out.fields.length; mj++) out.fieldIndex[out.fields[mj].id] = out.fields[mj];

    // 1e: a field that names a network, volume, secret or service the file
    // never declares is an error compose only reports at start — flag it
    // here instead. Read off f.from, which fieldsFor already worked out from
    // KEYS[...].from, so a volume's own reference and a Phase 2 plain-entry
    // reference (networks, secrets, configs, depends_on) are found the same
    // way rather than needing a second lookup through LIST_KEY, which cannot
    // resolve a 'list' binder back to the one key a given field lives under.
    for (var fi = 0; fi < out.fields.length; fi++) {
      var f = out.fields[fi];
      // A depends_on long-form row also carries f.from (see harvestDependsLong)
      // so its name part gets the same services dropdown every other from
      // field offers, but its OWN parts.value is the condition, not a
      // reference — checking it here would flag "service_healthy" as an
      // undeclared service. Excluded rather than taught a second reading of
      // parts.value, since nothing else with a `from` has this split.
      if (!f.from || f.binder === 'depends') continue;

      var val = f.parts.host ? f.parts.host.value : (f.parts.value ? f.parts.value.value : '');
      if (!val || val.indexOf('${') >= 0) continue;
      if (f.parts.host && val.indexOf('/') >= 0) continue;      // a path, not a named reference
      if (f.from === 'networks' && val === 'default') continue;

      if (out.declared[f.from].indexOf(val) < 0) {
        f.advice.push('no ' + FROM_WORD[f.from] + ' called ' + val + ' is defined in this file');
        // Networks only: an Unraid network (br0.2 and the like) is the
        // overwhelming case here, and declaring it is one predictable line
        // (see declareNetwork()) — volumes/secrets/configs/services have no
        // such single obvious fix, so they keep the plain sentence.
        if (f.from === 'networks') f.declareMissing = val;
      }
    }

    // PLAN_49: the kind of network each service is actually on — host,
    // something addressed on its own (macvlan/ipvlan), or bridge. Read ONLY
    // by the port-row sentences just below and by newEntry()'s Add button;
    // never by boxHtml()'s greying, which stays driven purely by whether the
    // file has somewhere to write a value. Bridge is what every unresolved
    // case becomes, on purpose — guessing "other" from missing information
    // would show the wrong sentence on every stack for the moment before the
    // network list arrives.
    var netKindOf = {};
    for (var ski = 0; ski < out.services.length; ski++) {
      var skName = out.services[ski].name;
      var skKind = 'bridge';
      var skFields = fieldsByService[skName] || [];

      var modeVal = '';
      for (var mfi = 0; mfi < skFields.length; mfi++) {
        var mf = skFields[mfi];
        if (mf.binder === 'setting' && mf.target === 'network_mode') {
          modeVal = mf.parts.value ? String(mf.parts.value.value).trim() : '';
          break;
        }
      }

      if (modeVal === 'host' || modeVal.indexOf('container:') === 0 || modeVal.indexOf('service:') === 0) {
        skKind = 'host';
      } else {
        for (var nfi = 0; nfi < skFields.length; nfi++) {
          var nf = skFields[nfi];
          if (nf.binder !== 'list' || nf.listKey !== 'networks') continue;
          var attachedName = nf.parts.value ? nf.parts.value.value : '';
          if (!attachedName) continue;
          var attachedDriver = resolveNetDriver(out, attachedName, netDrivers);
          if (attachedDriver === 'macvlan' || attachedDriver === 'ipvlan') { skKind = 'other'; break; }
        }
      }

      netKindOf[skName] = skKind;
      out.services[ski].netKind = skKind;
    }

    // The sentence under a port row on a host/macvlan/ipvlan service. Written
    // as advice, not lockReason: advice is rebuilt by refreshRanges() on every
    // commit, so a live edit to network_mode updates the sentence at once,
    // where a lockReason (stamped once here) would go stale until the next
    // full reparse. The old lockReason describes a bridge container and is
    // simply wrong on these two kinds, so it is cleared here too — otherwise
    // the row would show its false line AND the true one together.
    for (var pfi = 0; pfi < out.fields.length; pfi++) {
      var pf = out.fields[pfi];
      if (pf.binder !== 'port') continue;
      pf.netKind = netKindOf[pf.service] || 'bridge';
      if (pf.netKind !== 'host' && pf.netKind !== 'other') continue;

      if (pf.lockReason === 'compose picks the host port for this one' ||
          pf.lockReason === 'no host port is set here') {
        pf.lockReason = '';
      }

      var pfHost = pf.parts.host ? pf.parts.host.value : '';
      var pfContainer = pf.parts.container ? pf.parts.container.value : '';

      // Host networking gets a sentence because the row still shows both
      // numbers and the outer one quietly does nothing. A macvlan/ipvlan
      // service gets none: its outer box is not drawn at all (see the mapped
      // branch of fieldHtml() in stacks.js), so there is no misleading box to
      // explain, and a note under every port row saying the same thing is
      // noise. A host value the author wrote is still never hidden silently —
      // adviceText() says where it went whenever the file sets one.
      if (pf.netKind !== 'host') continue;

      pf.advice.push(pfHost && pfContainer
        ? 'This container shares the server\'s network, so the outer number here is ignored — the port inside the container is the one the web button opens.'
        : 'This container shares the server\'s network, so the port inside the container is the port on the server.');
    }

    // The Web page port field (PLAN_51) started out just showing whatever a
    // "[PORT:nnn]" marker said, but that number is the one thing measured as
    // unreliable on real files — the server ignores it outright and works the
    // port out from the service's own ports: list instead (see
    // staxx_webui_url()'s doc comment). Showing nnn as-is would let a save
    // write it in literally and silently turn a working link into a broken
    // one, so once netKind is known (just above) the field is corrected to
    // the number the button opens right now: the published (outside) half of
    // the FIRST ports: entry on a bridge service, the target (inside) half on
    // host/macvlan/ipvlan, and the marker's own number whenever there is no
    // half to read it from — no ports: at all, or a one-sided entry with
    // nothing on the side that kind needs. A literal address (webuiToken
    // false) is left exactly as harvestWebui() built it.
    for (var wsi = 0; wsi < out.services.length; wsi++) {
      var wsName = out.services[wsi].name;
      var webuiField = null, firstPortField = null;
      for (var wfi = 0; wfi < out.fields.length; wfi++) {
        var wf = out.fields[wfi];
        if (wf.service !== wsName) continue;
        if (!webuiField && wf.binder === 'setting' && wf.target === 'x-unraid.webui') webuiField = wf;
        if (!firstPortField && wf.binder === 'port' && wf.listKey === 'ports') firstPortField = wf;
      }
      if (!webuiField || !webuiField.webuiToken || !webuiField.parts.value) continue;

      var wsKind = netKindOf[wsName] || 'bridge';
      if (firstPortField) {
        var fpHost = firstPortField.parts.host ? firstPortField.parts.host.value : '';
        var fpContainer = firstPortField.parts.container ? firstPortField.parts.container.value : '';
        if (wsKind === 'bridge') {
          if (fpHost) webuiField.parts.value.value = fpHost;
        } else if (fpContainer) {
          webuiField.parts.value.value = fpContainer;
        }
      }
      // else: no ports: entry at all — leave the marker's own number showing,
      // already what parts.value.value holds.
    }

    // service_healthy only ever comes true if the named service really has a
    // healthcheck: — PLAN_7.md calls this the mistake a hand-edited file gets
    // wrong most often, so say so on the row rather than let someone pick a
    // condition that can never be met. Checked once every service's fields
    // are in out.fields, since it has to look at a DIFFERENT service's own
    // healthcheck leaves — harvestLeaves() offers all seven whether or not
    // the file has them, so "has one" means "at least one is not absent".
    for (var di = 0; di < out.fields.length; di++) {
      var df = out.fields[di];
      if (df.binder !== 'depends' || df.fold) continue;
      var depCond = df.parts.value ? df.parts.value.value : '';
      var depName = df.parts.name ? df.parts.name.value : '';
      if (depCond !== 'service_healthy' || !depName) continue;

      var hasCheck = false;
      var depFields = fieldsByService[depName] || [];
      for (var hi = 0; hi < depFields.length && !hasCheck; hi++) {
        if (depFields[hi].target.indexOf('healthcheck.') === 0 && !depFields[hi].absent) hasCheck = true;
      }
      if (!hasCheck) {
        df.advice.push('"' + depName + '" has no health check, so this will never come true — ' +
                        'add one to "' + depName + '", or choose a different condition here');
      }
    }

    // Docker refuses a fixed container name together with more than one
    // replica of the same service outright — flag both rows rather than let
    // the combination fail only on save. Only fires on a plain integer: a
    // replicas value written as '${COPIES}' or anything else that doesn't
    // parse already gets the interpolation note, and guessing past that would
    // be wrong as often as right.
    for (var ci = 0; ci < out.fields.length; ci++) {
      var cf = out.fields[ci];
      if (cf.target !== 'container_name') continue;
      var nameVal = cf.parts.value ? cf.parts.value.value : '';
      if (!nameVal) continue;

      var rf = null;
      var cfFields = fieldsByService[cf.service] || [];
      for (var rj = 0; rj < cfFields.length; rj++) {
        if (cfFields[rj].target === 'deploy.replicas') { rf = cfFields[rj]; break; }
      }
      if (!rf) continue;

      var repVal = rf.parts.value ? String(rf.parts.value.value).trim() : '';
      if (!/^\d+$/.test(repVal) || parseInt(repVal, 10) <= 1) continue;

      cf.advice.push('Docker refuses this together with more than one copy below — clear one of the two');
      rf.advice.push('Docker refuses more than one copy together with a fixed container name — clear one of the two');
    }

    out.index = buildIndex(out);
    return out;
  }

  /* =====================================================================
   * Mapping between the two panes
   * ===================================================================== */

  // Each field owns exactly one span of the file — which it did not, while
  // x-unraid restated compose keys and a field lived in two places at once.
  function buildIndex(form) {
    var idx = [];
    for (var i = 0; i < form.fields.length; i++) {
      var f = form.fields[i];
      if (f.range) idx.push({ start: f.range.start, end: f.range.end, id: f.id });
    }
    idx.sort(function (a, b) {
      return a.start - b.start || (a.end - a.start) - (b.end - b.start);
    });
    return idx;
  }

  function lineAtOffset(doc, offset) {
    var lo = 0, hi = doc.lineStart.length - 1;
    while (lo < hi) {
      var mid = (lo + hi + 1) >> 1;
      if (doc.lineStart[mid] <= offset) lo = mid; else hi = mid - 1;
    }
    return lo;
  }

  // The smallest span containing the line wins, so a field inside a service
  // beats the service itself.
  function fieldAtLine(form, line) {
    var best = null, bestSpan = Infinity;
    for (var i = 0; i < form.index.length; i++) {
      var e = form.index[i];
      if (e.start > line) break;
      if (line >= e.end) continue;
      var span = e.end - e.start;
      if (span <= bestSpan) { bestSpan = span; best = e.id; }
    }
    return best;
  }

  function serviceAtLine(form, line) {
    for (var i = 0; i < form.services.length; i++) {
      var s = form.services[i];
      if (s.range && line >= s.range.start && line < s.range.end) return s.name;
    }
    return null;
  }

  function fieldById(form, id) {
    // buildForm() always stamps fieldIndex once its fields are final; the
    // scan is only a fallback for a form object built some other way.
    if (form.fieldIndex) return form.fieldIndex[id] || null;
    for (var i = 0; i < form.fields.length; i++) {
      if (form.fields[i].id === id) return form.fields[i];
    }
    return null;
  }

  // Writes one box back into the document. `which` is 'value' for a plain
  // setting, or 'host' / 'container' for the two halves of a port or a mount.
  // Returns false when the box cannot be written — a refusal, not a failure,
  // and the form says so rather than guessing.
  // healthcheck.test's sibling — whichever of the mode/command pair `f` is
  // not — so setPart() can read the half that did not just change.
  function siblingTestField(form, f) {
    var want = f.testPart === 'mode' ? 'command' : 'mode';
    for (var i = 0; i < form.fields.length; i++) {
      var g = form.fields[i];
      if (g.service === f.service && g.testPart === want) return g;
    }
    return null;
  }

  // A service's own x-unraid.update.<key> pair, read fresh off the live
  // document rather than trusted from a harvest-time snapshot — the same
  // discipline ensurePath's getPair() closures follow (see its own comment),
  // and for the same reason: splice() re-parses the whole file, so anything
  // read before an earlier write in the same setPart() call is already
  // stale by the time this runs. Returns null wherever serviceMapOf, the
  // x-unraid map, or the update: map itself cannot be read.
  function ownUpdatePair(doc, service, key) {
    var svc = serviceMapOf(doc, service);
    var xu = svc && svc.value.pairs['x-unraid'];
    var xmap = xu && xu.value && xu.value.kind === 'map' ? xu.value : null;
    var upd = xmap ? xmap.pairs['update'] : null;
    var updMap = upd && upd.value && upd.value.kind === 'map' ? upd.value : null;
    return updMap ? (updMap.pairs[key] || null) : null;
  }

  function setPart(doc, form, id, which, value) {
    var f = fieldById(form, id);
    if (!f || f.locked) return false;
    var p = f.parts[which];
    // A locked part (an unreadable child of a long-form entry) has no spot,
    // so without this check it would fall into the phase-3c creation branch
    // below for any name that happens to be in NETWORK_ENTRY_EXTRAS and write
    // a second copy of a key the file already has.
    if (p && p.locked) return false;

    // The fourth creation case (PLAN_34 phase 3c): a known scalar extra a
    // network map entry's own map does not have a line for yet. `p` is
    // either absent altogether (an extra nothing pre-populated — priority,
    // interface_name…) or a blank `creatable` part harvestNetworksMap()
    // offered (ipv4_address, mac_address) — either way there is no spot to
    // write through, so this is checked ahead of the `if (!p) return false;`
    // below rather than folded into it. Scoped to `networks` map entries
    // only for now, matching the plan's own scope guard — ports, volumes,
    // secrets and configs entries still refuse an unwritten extra.
    if ((!p || !p.spot) && f.binder === 'list' && f.listKey === 'networks' && f.longForm &&
        NETWORK_ENTRY_EXTRAS.indexOf(which) >= 0) {
      if (!String(value).trim()) return true;
      var netEntry = networkEntryPair(doc, f.service, f.target);
      if (!netEntry) return false;
      return insertChild(doc, netEntry, which, value, null, false) >= 0;
    }
    if (!p) return false;

    // x-unraid.expose.websockets / .enabled (PLAN_176) — the one pair in
    // this file where ABSENT is the "on" state: nothing said already means
    // WebSockets allowed / the proxy host on, so switching either back on
    // removes the line rather than writing true, and only off is ever
    // spelled out — otherwise adopting an existing proxy host would rewrite
    // it on the very next save for no reason. Checked ahead of the generic
    // f.path branches below, which only remove a line on a BLANK value;
    // 'true' here means the same thing a blank value means everywhere else
    // in this block, so it has to be caught first. 'false' falls through to
    // the ordinary paths beneath, which already know f.type === 'boolean'
    // writes bare.
    if (f.path && which === 'value' &&
        (f.target === 'x-unraid.expose.websockets' || f.target === 'x-unraid.expose.enabled') &&
        String(value) === 'true') {
      return p.spot ? removeKey(doc, form, f.service, f.path) : true;
    }

    // The web-address port (PLAN_51) — the one field that reaches inside
    // x-unraid. Named explicitly rather than routed through the path-based
    // branches below: f.path is deliberately left unset (see harvestWebui()),
    // since both of those branches are wrong here — one deletes the whole
    // key when the box is cleared, the other creates a bare scalar when it
    // is filled in, and this field must do neither. A spot already there is
    // rewritten in place with a real address around it (a bare colon with no
    // digits after it counts as clearing the port, not deleting the line); no
    // spot means there is no webui: line yet, so filling it in has to build
    // one from scratch instead.
    if (f.target === 'x-unraid.webui' && which === 'value') {
      if (p.spot) {
        if (String(value) === String(p.value)) return true;
        return writeScalar(doc, p.spot, p.pre + value + p.post, p.spot.style);
      }
      if (!String(value).trim()) return true;
      // [IP] is what lets the plugin resolve a macvlan container's own
      // address rather than the server's — see staxx_webui_url() (PHP).
      return addNested(doc, form, f.service, ['x-unraid', 'webui'], 'http://[IP]:' + value + '/') >= 0;
    }

    // The two per-container update-policy rows (PLAN_150 phase 4a) — see
    // harvestUpdatePolicy()'s own comment for why neither carries a path.
    // `value` for When is 'default' | 'manual' | 'auto' | 'auto-immediate'
    // (Immediate is auto with delay: 0, not a mode word of its own); for
    // Notify me it is 'default' | 'no' | 'yes'.
    //
    // Never guesses over a value it could not confidently read on the way
    // in — an unknown mode word or a non-boolean notify (see
    // harvestUpdatePolicy()) is left exactly as it was, full stop, however
    // this field's own value is asked to change.
    if (f.target === 'x-unraid.update.mode' && which === 'value') {
      if (f.policy && f.policy.unreadable) return false;

      var modePair = ownUpdatePair(doc, f.service, 'mode');
      var delayPair = ownUpdatePair(doc, f.service, 'delay');
      var ownDelayZero = !!(delayPair && delayPair.value && delayPair.value.kind === 'scalar' &&
                             delayPair.value.value === '0');

      if (value === 'default') {
        var okD = true;
        // Delay is cleared first, while the mode key is still there to keep
        // update: from collapsing before its own removal is checked — see
        // removeKey()'s outermostEmptied(), which re-reads the block fresh
        // on every call and so sees exactly what the previous removal left.
        if (ownDelayZero) okD = removeUpdateKey(doc, f.service, ['x-unraid', 'update', 'delay']) && okD;
        if (modePair) okD = removeUpdateKey(doc, f.service, ['x-unraid', 'update', 'mode']) && okD;
        return okD;
      }

      var word = value === 'auto-immediate' ? 'auto' : value;   // 'manual' | 'auto'
      // Delayed and Manual both mean "no delay: 0 of this control's own
      // making" — only Immediate (below) ever writes one. A hand-written
      // delay holding anything else is never touched here.
      if (value !== 'auto-immediate' && ownDelayZero) {
        if (!removeUpdateKey(doc, f.service, ['x-unraid', 'update', 'delay'])) return false;
        modePair = ownUpdatePair(doc, f.service, 'mode');   // re-derive: may have moved
      }

      if (modePair && modePair.value && modePair.value.kind === 'scalar') {
        if (modePair.value.value !== word && !writeScalar(doc, scalarSpot(modePair.value), word, 'plain')) return false;
      } else if (modePair) {
        return false;   // an existing mode: line this parser cannot safely overwrite
      } else if (addNested(doc, form, f.service, ['x-unraid', 'update', 'mode'], word) < 0) {
        return false;
      }

      if (value === 'auto-immediate') {
        delayPair = ownUpdatePair(doc, f.service, 'delay');   // re-derive: mode write may have moved it
        if (delayPair && delayPair.value && delayPair.value.kind === 'scalar') {
          if (delayPair.value.value !== '0' && !writeScalar(doc, scalarSpot(delayPair.value), '0', 'plain')) return false;
        } else if (delayPair) {
          return false;   // an existing delay: line this parser cannot safely overwrite
        } else if (addNested(doc, form, f.service, ['x-unraid', 'update', 'delay'], '0') < 0) {
          return false;
        }
      }
      return true;
    }

    // The Notifications row (PLAN_155, superseding PLAN_154's per-event
    // Default/On/Off rows) — f.target is 'x-unraid.update.notify', `value`
    // is a plain object {found, installed, failed} of booleans. There is no
    // "Default" here any more: leaving the row untouched never calls this at
    // all, and flipping any one switch writes all three together, so a
    // container's own object always states a complete, unambiguous answer
    // rather than mixing its own choice for one event with a guess at what
    // it meant for the other two.
    if (f.target === 'x-unraid.update.notify' && which === 'value') {
      if (f.policy && f.policy.unreadable) return false;
      if (!value || typeof value !== 'object') return false;

      var notifyPair = ownUpdatePair(doc, f.service, 'notify');

      // The older boolean spelling can't hold three independent answers, so
      // the first flip replaces it outright with the object form.
      if (notifyPair && notifyPair.value && notifyPair.value.kind === 'scalar') {
        if (!removeUpdateKey(doc, f.service, ['x-unraid', 'update', 'notify'])) return false;
        notifyPair = null;
      }

      if (notifyPair && (!notifyPair.value || notifyPair.value.kind !== 'map')) return false;   // sealed/list/alias

      if (!notifyPair) {
        if (addNested(doc, form, f.service, ['x-unraid', 'update', 'notify'], null) < 0) return false;
      }

      for (var ei = 0; ei < NOTIFY_EVENTS.length; ei++) {
        var ev = NOTIFY_EVENTS[ei];
        var want = !!value[ev];
        var boolWord = want ? 'true' : 'false';
        var notifyMapPair = ownUpdatePair(doc, f.service, 'notify');
        // A freshly-created notify: key (the branch just above) is bare —
        // no value yet, never mind a map of pairs — so .value.pairs is only
        // safe to read once it genuinely holds a map. insertChild() itself
        // turns a bare key into one on its first child, same as the older
        // boolean-conversion path already relied on.
        var evPair = (notifyMapPair && notifyMapPair.value && notifyMapPair.value.kind === 'map')
          ? notifyMapPair.value.pairs[ev] : null;
        if (evPair && evPair.value && evPair.value.kind === 'scalar') {
          if (evPair.value.value !== boolWord && !writeScalar(doc, scalarSpot(evPair.value), boolWord, 'bare')) return false;
        } else if (evPair) {
          return false;   // an existing notify.<event> line this parser cannot safely overwrite
        } else if (!notifyMapPair || insertChild(doc, notifyMapPair, ev, boolWord, null, true) < 0) {
          return false;
        }
      }
      return true;
    }

    // healthcheck.test is one file line shown as two fields (see
    // harvestHealthTest() in compose-model.js), so editing either one has to
    // write both together — read live off the sibling rather than assumed,
    // since the sibling may itself be mid-edit. Checked ahead of the f.path
    // branch below: both test fields carry a path too (for fieldsFor()'s
    // bookkeeping), but must never reach addNested()/removeKey()'s flat,
    // one-key writes, which know nothing about the two-field split.
    //
    // Switching MODE is always written, even with a blank command — a
    // deliberate pick must never be a silent no-op, because nothing would
    // ever prompt a retry: the dropdown would show the new choice forever
    // while the file kept the old one, and every later edit to the command
    // box would go on being combined with the mode the file still has
    // (see PLAN_14.md). A blank COMMAND edit is the one case that keeps the
    // existing blank-writes-nothing leniency, because there the line already
    // says something sensible and typing-then-clearing should not disturb it.
    //
    // "No check" has no room for a command at all, so choosing it lets the
    // typed line go — but throwing it away outright is hostile if the switch
    // was a mis-click. It is kept on `doc` itself, not written into the file
    // (nothing else persists an in-progress edit nobody asked to save), and
    // handed back the moment the mode returns to one that can hold it again.
    if (f.testPart) {
      if (which !== 'value') return false;
      var sib = siblingTestField(form, f);
      if (!sib) return false;
      var modeField = f.testPart === 'mode' ? f : sib;
      var wasNone = !modeField.absent && modeField.parts.value.value === 'none';
      var mode    = f.testPart === 'mode'    ? value : (modeField.absent ? 'shell' : modeField.parts.value.value);
      var command = f.testPart === 'command' ? value : sib.parts.value.value;

      if (f.testPart === 'mode' && mode === 'none' && String(command).trim()) {
        doc.healthCmdStash = doc.healthCmdStash || {};
        doc.healthCmdStash[f.service] = command;
      } else if (f.testPart === 'mode' && wasNone && mode !== 'none' && !String(command).trim() &&
                 doc.healthCmdStash && doc.healthCmdStash[f.service]) {
        command = doc.healthCmdStash[f.service];
      }

      if (f.testPart === 'command' && (mode === 'shell' || mode === 'cmd') && !String(command).trim()) return true;
      return writeTest(doc, form, f.service, mode, command);
    }

    // A LEAVES sub-path — healthcheck.interval, deploy.resources.limits.cpus
    // — is a broken file when blank: compose rejects "interval: ''". So
    // clearing one that already has a line removes the line (and any parent
    // it leaves empty) instead of writing an empty value, via the same walk
    // Phase 3's whole-block removal uses.
    if (f.path && which === 'value' && p.spot && !String(value).trim()) {
      return removeKey(doc, form, f.service, f.path);
    }

    // Networks/volumes: the row's one box answers "driver, or created
    // outside this file" — the two can never both be written, so a swap
    // between them is a key change, not a text edit, and has to be handled
    // before the ordinary paths below (the in-place overwrite included,
    // since a file may already have a driver line whose spot this would
    // otherwise just be rewritten through). Guarded to fire only on an
    // actual swap — a plain rename of one driver to another never touches
    // this and keeps its line, comment and quoting via the overwrite below.
    if (f.binder === 'declared' && !f.path && which === 'value' && DECL_EXTERNAL_ROW[f.declKind] &&
        (value === EXTERNAL_CHOICE || p.value === EXTERNAL_CHOICE)) {
      if (String(value) === String(p.value)) return true;

      var declName = f.target.slice(f.declKind.length + 1);
      var primaryKey0 = DECL_PRIMARY[f.declKind];
      var declPair0 = declPairOf(doc, f.declKind, declName);
      if (!declPair0) return false;
      if (declPair0.value && declPair0.value.kind !== 'map') return false;

      // Drop both candidate lines unconditionally, whichever the file
      // actually had — the only way to guarantee the new one never lands as
      // a duplicate key beside a stale driver or external line.
      removeDeclKey(doc, f.declKind, declName, [primaryKey0]);
      removeDeclKey(doc, f.declKind, declName, ['external']);

      if (value === EXTERNAL_CHOICE) {
        return insertChild(doc, declPairOf(doc, f.declKind, declName), 'external', 'true', null, true) >= 0;
      }
      if (!String(value).trim()) return true;   // both gone is already a bare, valid declaration
      return insertChild(doc, declPairOf(doc, f.declKind, declName), primaryKey0, value) >= 0;
    }

    if (!p.spot) {
      // A declaration with nothing under it yet — "frontend_net:" and no
      // driver line — needs a nested insert rather than addSetting's
      // service-level one. A blank value leaves it exactly as it was: a
      // bare declaration is already a complete, valid one (an ordinary
      // bridge network), so there is nothing to write.
      if (f.binder === 'declared' && !f.path && which === 'value') {
        if (!String(value).trim()) return true;
        var block = doc.root.pairs[f.declKind];
        var declPair = block && block.value && block.value.kind === 'map'
                        ? block.value.pairs[f.target.slice(f.declKind.length + 1)] : null;
        var primaryKey = DECL_PRIMARY[f.declKind];
        if (!declPair || !primaryKey) return false;
        // insertChild() appends an indented child under declPair's own value
        // node, which only has somewhere to put one when that node is a map
        // (settings already exist) or absent (still a bare declaration). A
        // flow map, anchor or alias parses to an 'opaque' node that cannot
        // take a child — appending one there is what produced a file real
        // compose refused to parse at all, not merely one it read oddly.
        // Fix 1 already locks the row so this control is never offered, but
        // refuse here too rather than trust that no later path ever reaches
        // this with an unlocked field — belt and braces for one bug.
        if (declPair.value && declPair.value.kind !== 'map') return false;
        return insertChild(doc, declPair, primaryKey, value) >= 0;
      }
      // A declaration's own absent leaf (external, name, internal,
      // attachable — PLAN_34 phase 3b) needs addDeclNested() rather than
      // addNested(): a declaration has no enclosing service, and
      // declaredFields() builds these fields with `service: ''`, so
      // addNested's serviceMapOf(doc, '') lookup would just fail. Checked
      // ahead of the generic f.path branch below for exactly that reason —
      // both carry a path, but only one of them has a service to resolve.
      if (f.binder === 'declared' && f.path && which === 'value') {
        if (!String(value).trim()) return true;
        return addDeclNested(doc, form, f.declKind, f.declName, f.path, value, f.type === 'boolean') >= 0;
      }
      // A LEAVES sub-path with no line yet. Its target is dotted
      // ("healthcheck.interval"), which is not itself a compose key, so it
      // needs addNested's walk rather than addSetting's flat insert — but
      // the blank-writes-nothing rule below is the same one, for the same
      // reason.
      if (f.path && which === 'value') {
        if (!String(value).trim()) return true;
        // Same bare choice as the overwrite path below: a freshly-created
        // healthcheck.disable line must be a real boolean, not a quoted one.
        return addNested(doc, form, f.service, f.path, value, f.type === 'boolean') >= 0;
      }
      // An absent Container slot has no line yet. A blank must write nothing
      // — typing into an empty box and moving on must not plant a bare
      // "restart:" in the file just because the box was focused. Anything
      // else creates the line, key and value together, via addSetting.
      if (!f.absent || which !== 'value') return false;
      if (!String(value).trim()) return true;
      return addSetting(doc, form, f.service, f.target, value, f.type === 'boolean') >= 0;
    }
    // Writing a value back unchanged must never touch the file. Beyond being
    // wasteful it is a correctness rule: emitScalar quotes a bare true or false to
    // stop a string being misread as a boolean, so re-emitting an unquoted `true`
    // would rewrite the line it came from. Nothing here needs to decide what the
    // value means when the answer is "leave it exactly as it was".
    if (String(value) === String(p.value)) return true;
    // Clearing a network map entry's own fixed address or hardware address
    // (PLAN_203) must remove the line, not just blank the box — the file is
    // a map here, so its pairs are ordinary key/value lines a spliceBlock()
    // can take out cleanly, unlike the list items below. Refuses rather than
    // risks it when the entry is no longer a plain block map (an anchor, an
    // alias, a flow map…), when the pair cannot be found, when it sits on
    // the entry's own key line (only a flow entry does that, and that shape
    // is already refused by the block-map check — kept as belt and braces),
    // or when the spot has moved since the form was read.
    if (f.binder === 'list' && f.listKey === 'networks' && f.longForm &&
        which !== 'value' && NETWORK_ENTRY_EXTRAS.indexOf(which) >= 0 &&
        p.spot && !String(value).trim()) {
      if (spotStale(doc, p.spot)) return false;   // see writeScalar / PLAN_66
      var netEntry2 = networkEntryPair(doc, f.service, f.target);
      if (!netEntry2 || !netEntry2.value || netEntry2.value.kind !== 'map') return false;
      var extraPair = netEntry2.value.pairs[which];
      if (!extraPair || extraPair.start === netEntry2.start) return false;
      spliceBlock(doc, extraPair.leadStart, extraPair.end);
      return true;
    }
    // A long-form entry's parts are each their own line, and compose refuses
    // an empty one exactly as it refuses "interval: ''" — but there is no
    // removeKey() for a line inside a numbered list item, only for a key
    // under a service, so a blank edit here can only write nothing and
    // report success. Deleting the line itself is the Compose view's job.
    // A networks: map entry's extras are the one long-form exception — they
    // are removed above instead of just left blank.
    if (f.longForm && !String(value).trim()) return true;
    // A list entry cleared to nothing leaves its dash with nothing after it —
    // the shape the Add button already writes — rather than "- ''", which is a
    // real empty string and reads back as an entry that has a value. One shape
    // for "nothing here yet" is what lets stashSection recognise one. The body
    // is writeScalar's, without the emitScalar step: emitScalar('') is "''",
    // which is exactly what must not be written here.
    //
    // A map entry (networks: written as a map, see harvestNetworksMap) binds
    // its name through the same 'value' part, but there is no dash to leave
    // behind: the spot covers the key text only, so blanking it that way
    // leaves a bare ":", and writing it the ordinary way leaves "''". An
    // entry with no name is not a shape worth having either, so a blank name
    // writes nothing — removing the entry is what the × is for.
    if (f.binder === 'list' && which === 'value' && !String(value).trim()) {
      if (p.spot.isKey) return true;
      if (spotStale(doc, p.spot)) return false;   // see writeScalar / PLAN_66
      var bare = doc.lines[p.spot.line];
      doc.lines[p.spot.line] = bare.slice(0, p.spot.col) + bare.slice(p.spot.col + p.spot.len);
      splice(doc, 0, 0, []);                  // re-parse, no line count change
      return true;
    }
    // A field the form marks as a real boolean writes true/false bare, not
    // quoted — needsQuoting() is right to quote the string "true", but a
    // dropdown choosing the boolean true means the boolean, not the word.
    // Only turns on for an already-plain line: a file that wrote
    // privileged: "true" meant a string, and quoting is never removed.
    var style = p.spot.style;
    if (f.type === 'boolean' && p.spot.style === 'plain' && /^(true|false)$/.test(String(value))) style = 'bare';
    return writeScalar(doc, p.spot, p.pre + value + p.post, style);
  }

  // Kept for the common single-box case, and for the tests.
  function setValue(doc, form, id, value) {
    return setPart(doc, form, id, 'value', value);
  }

  // Writes the note beside a value along with both markers. Clearing all three
  // removes the comment altogether rather than leaving a bare '#' behind.
  function setComment(doc, form, id, note, secret, required) {
    var f = fieldById(form, id);
    if (!f || !f.commentSpot) return false;
    var at = f.commentSpot;
    if (spotStale(doc, at)) return false;       // see writeScalar / PLAN_66

    var line = doc.lines[at.line];
    var head = line.slice(0, at.col).replace(/[ \t]+$/, '');
    doc.lines[at.line] = head +
      emitComment(String(note || '').trim(), !!secret, !!required, at.pad);
    splice(doc, 0, 0, []);
    return true;
  }

  /* =====================================================================
   * Adding and removing entries
   * =====================================================================
   *
   * The rule that shapes all of this: removing the LAST entry of a list has to
   * remove the list's key too, because a bare "ports:" is null and compose
   * rejects the file. Which means the control that adds one back cannot live
   * on the list — it would disappear along with it. It lives on the service,
   * and addItem() below writes the key and its first entry together when the
   * key is not there.
   */

  function pad(n) {
    return n > 0 ? ' '.repeat(n) : '';
  }

  // The services: map of a parsed document, or null when the file has none
  // (or its root is not a map). One definition for every script that needs it.
  function servicesMapOf(doc) {
    var svc = doc.root && doc.root.kind === 'map' ? doc.root.pairs['services'] : null;
    return svc && svc.value && svc.value.kind === 'map' ? svc.value : null;
  }

  /** The pair holding one service's block, or null if it cannot be read. */
  function serviceMapOf(doc, name) {
    var map = servicesMapOf(doc);
    var p = map ? map.pairs[name] : null;
    return p && p.value && p.value.kind === 'map' ? p : null;
  }

  /** The pair holding one `networks:` map entry under a service — the mapping
   * key harvestNetworksMap() reads as the entry's own name — or null if it
   * cannot be found. setPart()'s fourth creation case (PLAN_34 phase 3c)
   * uses this to insert a missing scalar extra (ipv4_address, mac_address…)
   * under the entry's own map. */
  function networkEntryPair(doc, service, name) {
    var svc = serviceMapOf(doc, service);
    var nw = svc && svc.value.pairs['networks'];
    return nw && nw.value && nw.value.kind === 'map' ? (nw.value.pairs[name] || null) : null;
  }

  /**
   * Turns a service's `networks:` from a plain list of names into a map of
   * them — one bare "name:" per entry, nothing else changed — so a name
   * written as "- backend" gains a line to hang a fixed address or a hardware
   * address on (PLAN_34 phase 5; harvestNetworksMap() above is what then
   * offers those two blank boxes on it).
   *
   * Whole-block by design: YAML cannot mix a sequence and a mapping under one
   * key, so promoting one name promotes every name in this service's list.
   *
   * Refuses, leaving the file untouched, the moment any entry is something
   * this cannot safely turn into a bare key: an anchor, an alias, a merge
   * key, a flow sequence, anything else the parser sealed, an entry written
   * as its own block ("- name: value"), or a dash with no name at all.
   * Partial promotion of a block is worse than none.
   *
   * Rebuilt line by line rather than as one new block, so a trailing "# ..."
   * comment on an entry's own line rides onto its new key line, and any
   * blank line or standalone comment between entries is copied through
   * untouched — the naive version of this (see writeTest()'s own note on the
   * one comment it knowingly drops) loses exactly this.
   *
   * -> { ok: true }
   * -> { ok: false, error: '<what to do next>' }
   */
  function promoteNetworksList(doc, service) {
    var svc = serviceMapOf(doc, service);
    var pair = svc && svc.value.pairs['networks'];
    var v = pair ? pair.value : null;
    if (!v || v.kind !== 'seq') {
      return { ok: false, error: 'There is no list of networks here to change.' };
    }

    var i;
    for (i = 0; i < v.items.length; i++) {
      var chk = v.items[i].value;
      if (!chk) {
        return { ok: false, error: 'One of these entries has no name yet, so it cannot become a setting.' };
      }
      if (chk.kind === 'opaque') {
        return { ok: false, error: 'One of these entries cannot be changed here, because ' + lockReason(chk.reason) + '.' };
      }
      if (chk.kind !== 'scalar') {
        return { ok: false, error: 'One of these entries is written as a block of its own, so it cannot be turned into a setting.' };
      }
    }

    // Every entry is a plain name, so rewrite each one's own line in place
    // and copy every other line in the span verbatim.
    var lines = [];
    for (i = v.start; i < v.end; i++) {
      var owner = null;
      for (var j = 0; j < v.items.length; j++) {
        if (i >= v.items[j].start && i < v.items[j].end) { owner = v.items[j]; break; }
      }
      lines.push(owner ? pad(v.indent) + owner.value.raw + ':' + (owner.value.comment || '') : doc.lines[i]);
    }

    splice(doc, v.start, v.end - v.start, lines);
    return { ok: true };
  }

  // A name not already in use, so that two adds in a row cannot produce two
  // fields sharing one id.
  function freeName(taken, base, joiner) {
    if (taken.indexOf(base) < 0) return base;
    for (var n = 2; n < 200; n++) {
      if (taken.indexOf(base + (joiner || '') + n) < 0) return base + (joiner || '') + n;
    }
    return base + (joiner || '') + '-new';
  }

  // `value` is an entry the caller already knows it wants — the device picker
  // supplying a real device rather than accepting the placeholder below. It is
  // used verbatim, because inventing a unique variant of a chosen device would
  // produce a path to hardware that does not exist. Whether it duplicates
  // something already in the file is the caller's question, since only the
  // caller knows what to say about it.
  function newEntry(binder, taken, service, shape, value, listKey, declared, netKind) {
    if (typeof value === 'string' && value !== '') return value;

    if (binder === 'port') {
      // Always quoted. Unquoted, YAML 1.1 reads 22:22 as a sexagesimal number
      // and compose is handed 1342 — the classic way a hand-written compose
      // file goes wrong, and not one to reintroduce from this side.
      //
      // On a CONFIRMED host/macvlan/ipvlan service (PLAN_49) there is nowhere
      // for a mapping to go — nothing is mapped on those networks — so a
      // single container-side number is written instead of a two-sided
      // mapping; the number itself is plain 8080 counted up, same as the
      // two-sided branch below (PLAN_51 dropped the guess this used to make
      // from the file's own web address). Gated on a confirmed kind only:
      // while the network list has not answered yet, every service reads as
      // 'bridge' (see buildForm's post-pass) and this keeps writing today's
      // two-sided shape, byte-for-byte unchanged.
      var n = 8080;
      while (taken.indexOf(n + '/tcp') >= 0) n++;
      if (netKind === 'host' || netKind === 'other') return '"' + n + '"';
      return '"' + n + ':' + n + '"';
    }
    if (binder === 'volume') {
      return '/mnt/user/appdata/' + service + ':' + freeName(taken, '/data');
    }
    if (binder === 'device') {
      var d = freeName(taken, '/dev/dri');
      return d + ':' + d;
    }
    if (binder === 'list') {
      // A map-shaped list — only networks: ever takes this form under a
      // service — needs a "name:" line, since a bare word is not a valid
      // mapping entry; addItem's own v.kind === 'map' branch splices this
      // return value straight in with no key/dash of its own.
      var mapSuffix = shape === 'map' ? ':' : '';

      // These three render as a suggestion box — a text box with a dropdown
      // attached (see choiceFor() in stacks.js) — and a browser only offers
      // the suggestions that match what is already in the box. A placeholder
      // there hides the very list the Add button was pressed to see, so they
      // start empty instead. addService() writes a blank `image:` for the same
      // reason. Everything else here is a plain box, where a placeholder shows
      // the shape of the thing wanted and costs nothing.
      if (listKey === 'cap_add' || listKey === 'cap_drop' || listKey === 'profiles') return '' + mapSuffix;

      // A key with a declared-name namespace (networks, secrets, configs,
      // depends_on) offers the first name not already on this service, so
      // the add button hands over something that is already valid rather
      // than a word the user must remember to replace. Everything else is a
      // fixed, obviously-a-placeholder literal.
      var spec = KEYS[listKey] || {};
      if (spec.from && declared) {
        for (var d2 = 0; d2 < declared.length; d2++) {
          if (taken.indexOf(declared[d2]) < 0) return declared[d2] + mapSuffix;
        }
      }
      var LIST_PLACEHOLDER = {
        networks: 'default', dns: '1.1.1.1', expose: '8080', env_file: './app.env',
        depends_on: 'other-service', secrets: 'my_secret', configs: 'my_config'
      };
      var base = LIST_PLACEHOLDER[listKey] || 'value';

      // expose is a bare port number and dns an IP address, so a text suffix
      // ("8080-2", "1.1.1.1-2") would look like a valid value while not being
      // one — increment the number/last octet instead, same as the port
      // binder above.
      if (listKey === 'expose') {
        var pn = parseInt(base, 10);
        while (taken.indexOf(String(pn)) >= 0) pn++;
        return String(pn) + mapSuffix;
      }
      if (listKey === 'dns') {
        var octets = base.split('.'), last = parseInt(octets[3], 10), candidate;
        do {
          candidate = octets.slice(0, 3).join('.') + '.' + last;
          last++;
        } while (taken.indexOf(candidate) >= 0);
        return candidate + mapSuffix;
      }
      // Everything else here is an obvious placeholder already, and the new
      // box's text is selected for overtyping immediately (structuralEdit in
      // stacks.js), so a suffix is enough.
      return freeName(taken, base, '-') + mapSuffix;
    }
    // A plain word rather than "". Quoting is never removed once it is there,
    // so an empty double-quoted placeholder would leave every variable added
    // through the form quoted for the rest of the file's life.
    var name = freeName(taken, binder === 'label' ? 'com.example.label' : 'NEW_VARIABLE', '_');
    return name + (shape === 'map' ? ': value' : '=value');
  }

  /**
   * Add one entry to a service's list, creating the list if it is not there.
   * Returns the line the new entry landed on, or -1 if it was refused.
   *
   * `value` is optional and, when given, is written instead of a placeholder.
   * `listKey` is the compose key to append to — needed for a 'list' binder,
   * which covers eight keys and so cannot be looked up from the binder alone.
   */
  function addItem(doc, form, service, binder, value, listKey) {
    var key = listKey || LIST_KEY[binder];
    if (!key) return -1;

    var svc = serviceMapOf(doc, service);
    if (!svc) return -1;

    var spec = KEYS[key] || {};
    var declared = spec.from ? form.declared[spec.from] : null;

    // Read off the model rather than adding a new parameter to every DOM-side
    // caller — buildForm() already worked this out and stamped it on the
    // service (PLAN_49). Only newEntry()'s port branch looks at it.
    var netKind = 'bridge';
    for (var si = 0; si < form.services.length; si++) {
      if (form.services[si].name === service) {
        netKind = form.services[si].netKind || 'bridge';
        break;
      }
    }

    var taken = [], i;
    for (i = 0; i < form.fields.length; i++) {
      var ff = form.fields[i];
      // A 'list' binder covers several keys at once, so "taken" must be
      // scoped to this key too — otherwise a name already used under
      // depends_on would wrongly block the same name being offered under
      // networks.
      if (ff.service === service && ff.binder === binder && (binder !== 'list' || ff.listKey === key)) {
        taken.push(ff.target);
      }
    }

    var pair = svc.value.pairs[key];
    var v    = pair ? pair.value : null;

    // Anything we could not read, we do not write into either.
    if (v && (v.kind === 'opaque' || v.kind === 'scalar')) return -1;

    if (v && v.kind === 'seq') {
      // Copy the gap after the dash from the last item, so a file written as
      // "-   /data" stays written that way.
      var gap = ' ';
      if (v.items.length) {
        var last = v.items[v.items.length - 1];
        gap = pad(Math.max(1, last.contentCol - last.indent - 1));
      }
      splice(doc, v.end, 0,
             [pad(v.indent) + '-' + gap + newEntry(binder, taken, service, 'seq', value, key, declared, netKind)]);
      return v.end;
    }

    if (v && v.kind === 'map') {
      splice(doc, v.end, 0, [pad(v.indent) + newEntry(binder, taken, service, 'map', value, key, declared, netKind)]);
      return v.end;
    }

    if (pair) {                       // "ports:" with nothing under it
      var at = pair.end;
      splice(doc, at, 0,
             [pad(pair.indent + 2) + '- ' + newEntry(binder, taken, service, 'seq', value, key, declared, netKind)]);
      return at;
    }

    // The key is not there at all, so write it and its first entry together —
    // the file is never left holding a key with nothing under it.
    //
    // Positioned after the last key that is NOT x-unraid. That block sits last
    // in every file in the corpus, and a new volumes: landing underneath the
    // metadata would read as part of it.
    var indent = svc.value.indent;
    var after  = null;
    for (i = 0; i < svc.value.keys.length; i++) {
      if (svc.value.keys[i] === 'x-unraid') continue;
      after = svc.value.pairs[svc.value.keys[i]];
    }

    var to    = after ? after.end : svc.value.start + 1;
    var lines = [];

    // Match the file's own habit: if the key above this one is separated from
    // its neighbour by a blank line, the new block gets one too.
    if (after && after.leadStart > 0 && doc.lines[after.leadStart - 1] !== undefined &&
        doc.lines[after.leadStart - 1].trim() === '') {
      lines.push('');
    }

    lines.push(pad(indent) + key + ':');
    lines.push(binder === 'env' || binder === 'label'
      ? pad(indent + 2) + newEntry(binder, taken, service, 'map', value, key, declared, netKind)
      : pad(indent + 2) + '- ' + newEntry(binder, taken, service, 'seq', value, key, declared, netKind));

    splice(doc, to, 0, lines);
    return to + lines.length - 1;
  }

  // Writes one `key: value` line as a child of `pair`, at whatever column
  // that parent's existing children already sit at (two in from the parent
  // when it has none yet).
  // Shared rather than copied because a declaration's driver, a service's
  // setting and (later) a healthcheck's timings are the same write at three
  // different depths — see PLAN_7.md.
  //
  // `value` of null/undefined writes a bare "key:" — a complete declaration
  // on its own (an ordinary bridge network) — rather than refusing for want
  // of something to emit. `before` names a sibling key the new line must
  // land ahead of; addSetting uses it to keep a settings block's x-unraid
  // tail last. Works whether `pair` already has a map under it or nothing at
  // all, which is what lets addDeclared reuse this for a brand-new block.
  //
  // `bare`, when true, writes true/false unquoted rather than through the
  // usual plain-style quoting rules — see setPart's own bare choice, which
  // this mirrors for a value that has no existing line to inherit style from.
  //
  // Returns the inserted line number, or -1 when emitScalar refuses the value.
  function insertChild(doc, pair, key, value, before, bare) {
    if (hasUnreadTail(doc)) return -1;

    var raw = null;
    if (value !== undefined && value !== null) {
      raw = emitScalar(value, bare ? 'bare' : 'plain', false);
      if (raw === null) return -1;
    }

    var map = pair.value && pair.value.kind === 'map' ? pair.value : null;
    // A parent that already holds something other than a map (a flow `{}` or
    // `{A: b}`, a scalar) cannot take a child line: it would land as an orphan
    // under a value that is already complete and corrupt the file.
    if (pair.value && !map) return -1;
    // A second copy of the same key is a corrupted file — compose (and any
    // human reading it) only ever sees the last one. Every caller here was
    // already trusting the key it named stayed absent (freeName, a form
    // field's own p.spot check, a pair just created); the one place that was
    // not true is x-unraid's own presentation fields, which the form does not
    // model at all — the project-link feature was only saved from this by a
    // separate "already recorded" check on the server (PLAN_84).
    if (map && map.pairs[key]) return -1;
    // The parent's own children decide the column. A file that nests by four must
    // not have a two-space step forced into it — the line lands at a depth that
    // belongs to nothing and compose refuses the file.
    var indent = map ? map.indent : pair.indent + 2;

    // "before" only actually works when that key is the LAST one in the map:
    // this walks every child, skipping the named one, and keeps whichever
    // pair it saw last — which is the true last key whenever "before" itself
    // sits anywhere but the end. At the top level x-unraid is rarely last
    // (services: etc. follow it), so callers passing before: 'x-unraid' here
    // have always actually appended at the end of the map, not landed just
    // above it. PLAN_67 names this outright rather than "fixing" it: nothing
    // relies on it being fixed, and top-level ordering is now tidy()'s job.
    var after = null, i;
    if (map) {
      for (i = 0; i < map.keys.length; i++) {
        if (map.keys[i] === before) continue;
        after = map.pairs[map.keys[i]];
      }
    }

    var to    = after ? after.end : (map ? map.start : pair.end);
    var lines = [];

    // Match the file's own habit: if the key above this one is separated from
    // its neighbour by a blank line, the new line gets one too.
    if (after && after.leadStart > 0 && doc.lines[after.leadStart - 1] !== undefined &&
        doc.lines[after.leadStart - 1].trim() === '') {
      lines.push('');
    }

    // emitScalar decides whether the name needs quotes (a number-shaped name,
    // since compose refuses a number as a key; one holding ": " or " #").
    var keyRaw = emitScalar(key, 'plain', true);
    if (keyRaw === null) return -1;
    lines.push(pad(indent) + keyRaw + (raw === null ? ':' : ': ' + raw));

    splice(doc, to, 0, lines);
    return to + lines.length - 1;
  }

  /**
   * Add a plain setting (one of ALWAYS) that has no line in the file yet.
   * There is no "taken" name check here, unlike addItem — a setting key is
   * unique by definition, so no placeholder needs to dodge a collision.
   *
   * Returns the inserted line number, or -1 when the value cannot be written
   * or the service cannot be read.
   */
  function addSetting(doc, form, service, key, value, bare) {
    var svc = serviceMapOf(doc, service);
    if (!svc) return -1;
    return insertChild(doc, svc, key, value, 'x-unraid', bare);
  }

  /**
   * Walks `path` from `getPair()`, creating each missing level as a bare key
   * via insertChild, and returns the pair sitting at the end of it — freshly
   * created if it did not exist, found as-is if it did. An empty `path`
   * returns getPair() itself, unchecked, the same as a zero-length walk.
   *
   * splice() (called by insertChild) fully re-parses the document, so every
   * pair held before it runs is stale the instant it returns — which is why
   * a level just created is not reused: the whole walk restarts from
   * getPair() so every position is read fresh. `getPair` is a function
   * rather than a pair for exactly this reason: addNested re-derives its
   * start from serviceMapOf, and the x-unraid section stash re-derives its
   * from the document root, and both need that lookup repeated after a
   * restart, not just the first time.
   *
   * One insert per missing level and no more — insertChild reports where it
   * wrote, not whether the re-parse then read it back as the child it was
   * meant to be, and in a file whose own indentation is inconsistent it is
   * not, so the level still looks missing on the next pass. A snapshot is
   * taken up front, so any of that — a sealed/opaque/scalar level, an insert
   * that does not read back, or running out of tries — restores the file to
   * exactly what it was and returns null rather than leaving the levels it
   * did manage to insert behind. Every caller inherits the rollback this way
   * instead of having to remember its own.
   */
  function ensurePath(doc, getPair, path, top) {
    var before = doc.lines.slice();
    function refuse() {
      doc.lines = before;
      splice(doc, 0, 0, []);
      return null;
    }

    for (var tries = path.length; ; tries--) {
      if (hasUnreadTail(doc)) return refuse();

      var pair = getPair();
      if (!pair) return refuse();

      var i;
      for (i = 0; i < path.length; i++) {
        var map = pair.value && pair.value.kind === 'map' ? pair.value : null;
        if (pair.value && !map) return refuse();
        var next = map ? map.pairs[path[i]] : null;
        if (!next) break;
        pair = next;
      }
      if (i === path.length) return pair;

      if (tries <= 0) return refuse();
      if (insertChild(doc, pair, path[i], null, i === 0 ? top : null) < 0) return refuse();
      // Loop restarts the walk from getPair() — see the docblock above for why.
    }
  }

  /**
   * Writes a value nested any number of levels under a service — the
   * primitive PLAN_7.md names as the shared blocker for turning on an empty
   * healthcheck/deploy group. ensurePath creates every level up to the
   * leaf's own parent; the leaf itself is written here, since only the
   * caller knows whether it is a plain value or (Phase 8) a section stash's
   * raw JSON line.
   *
   * Returns -1, rather than guessing, whenever a level along the way is
   * sealed, opaque, or a scalar — inserting into something the parser could
   * not read is how a working file gets corrupted. ensurePath rolls back its
   * own partial work, but the leaf write below is one more step it does not
   * cover — a snapshot here restores the levels ensurePath *did* create if
   * that last write is what fails.
   */
  // Retracts the commented placeholder meta-scaffold.js wrote for `key`,
  // once a real line for it has just been written into the same block —
  // otherwise a stack ends up with both a real `webui:` and a `# webui:`
  // comment insisting it is unset. Mirrors that file's hasPlaceholder()/
  // blockExtent() rather than importing them: this is the model's own
  // structural-write path and must not depend on a form-side helper, and
  // both sides are entangled enough with parser internals that copying the
  // handful of lines is clearer than sharing them.
  //
  // `pair` must be freshly read — splice() re-parses, so whatever the
  // caller held before its own insertChild() call is stale by the time this
  // runs. Silently does nothing if there is no map, no matching placeholder,
  // or removing it would leave the block with nothing under it at all: this
  // is a tidy-up, not something a write can fail over.
  //
  // `inner` is set for a field one level deeper than a direct child of
  // `pair` (update.mode, update.delay) — meta-scaffold.js writes such a
  // field's placeholder as a comment INSIDE the outer block, indented two
  // extra spaces past the plain "# key:" shape a direct child gets, because
  // the nesting lives inside the comment text rather than in a real child
  // block. Requiring those two extra spaces here is what stops a direct
  // child's own placeholder (e.g. "# mode:", if one ever existed) from
  // being mistaken for the nested one, and vice versa.
  function removePlaceholder(doc, pair, key, inner) {
    if (hasUnreadTail(doc)) return;
    var map = pair.value;
    if (!map || map.kind !== 'map') return;
    var childIndent = map.indent;

    // Same physical-extent walk as meta-scaffold's blockExtent(): from the
    // line after the key to the last line still indented deeper than it —
    // deliberately not pair.value.end, for the same reason given there.
    var end = pair.start + 1, i = pair.start + 1;
    while (i < doc.lines.length) {
      var line = doc.lines[i];
      if (!/^\s*$/.test(line)) {
        var lead = line.match(/^[ \t]*/)[0].length;
        if (lead <= pair.indent) break;
        end = i + 1;
      }
      i++;
    }
    if (end - pair.start - 1 <= 1) return; // the block has nothing to spare

    var prefix = pad(childIndent) + '#';
    var re = new RegExp('^' + key.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*:');
    for (i = pair.start + 1; i < end; i++) {
      var line = doc.lines[i];
      if (line.slice(0, prefix.length) !== prefix) continue;
      var rest = line.slice(prefix.length);
      if (inner) {
        var lead = rest.match(/^\s*/)[0];
        if (lead.length < 2) continue;
        rest = rest.slice(lead.length);
      } else {
        rest = rest.replace(/^\s+/, '');
      }
      if (!re.test(rest)) continue;
      splice(doc, i, 1, []);
      return;
    }
  }

  function addNested(doc, form, service, path, value, bare) {
    var before = doc.lines.slice();
    var pair = ensurePath(doc, function () { return serviceMapOf(doc, service); },
                          path.slice(0, -1), 'x-unraid');
    // The loop inside ensurePath only checks a level before descending past
    // it, so the leaf's immediate parent — reached only when path.length is
    // 1, or by falling out of the walk otherwise — needs the same check
    // every intermediate level gets: a scalar, anchor or flow value here is
    // exactly as unsafe to write a child into as one higher up the path.
    if (!pair || (pair.value && pair.value.kind !== 'map')) return -1;
    var at = insertChild(doc, pair, path[path.length - 1], value,
                         path.length === 1 ? 'x-unraid' : null, bare);
    if (at < 0) { doc.lines = before; splice(doc, 0, 0, []); }
    // A direct child of x-unraid (path.length 2, e.g. webui) has its
    // placeholder in the same block this just wrote into.
    else if (path.length === 2 && path[0] === 'x-unraid') {
      var fresh = ensurePath(doc, function () { return serviceMapOf(doc, service); },
                            path.slice(0, -1), 'x-unraid');
      if (fresh) removePlaceholder(doc, fresh, path[path.length - 1]);
    }
    // A field nested one level deeper still (update.mode, update.delay)
    // writes into an inner block this call itself created — but
    // meta-scaffold.js never wrote a placeholder comment there, because the
    // nesting lives inside the comment text of the OUTER x-unraid block
    // (see removePlaceholder's `inner` note). So the search has to re-derive
    // that outer pair, not the one just written into.
    else if (path.length === 3 && path[0] === 'x-unraid') {
      var outer = ensurePath(doc, function () { return serviceMapOf(doc, service); },
                             path.slice(0, 1), 'x-unraid');
      if (outer) removePlaceholder(doc, outer, path[2], true);
    }
    return at;
  }

  /** The pair holding one top-level declaration (networks.foo, volumes.bar…),
   * or null if it cannot be read. serviceMapOf's sibling one level shallower
   * — a declaration has no services: layer above it — for addDeclNested's
   * root-resolver closure below.
   */
  function declPairOf(doc, kind, name) {
    if (!doc.root || doc.root.kind !== 'map') return null;
    var block = doc.root.pairs[kind];
    if (!block || !block.value || block.value.kind !== 'map') return null;
    return block.value.pairs[name] || null;
  }

  /**
   * addNested's sibling for a top-level declaration rather than a service —
   * PLAN_34 phase 3's declaration-scoped child insert. Everything else is
   * identical: ensurePath and insertChild take a root-resolver closure and a
   * pair respectively, so addNested's own hardcoding of serviceMapOf is the
   * only thing that made it service-only, and this is the same walk pointed
   * at declPairOf instead. There is no x-unraid tail to keep last at this
   * level (a declaration carries no metadata block of its own), so `top` is
   * omitted where addNested passes one.
   *
   * Returns -1, rather than guessing, whenever a level along the way is
   * sealed, opaque, or a scalar — inserting into something the parser could
   * not read is how a working file gets corrupted (the same guard Phase 0
   * put in setPart's own declaration branch, for the same reason). Same
   * snapshot as addNested, and for the same reason: the leaf write below is
   * one step ensurePath's own rollback does not reach.
   */
  function addDeclNested(doc, form, kind, name, path, value, bare) {
    var before = doc.lines.slice();
    var pair = ensurePath(doc, function () { return declPairOf(doc, kind, name); },
                          path.slice(0, -1));
    if (!pair || (pair.value && pair.value.kind !== 'map')) return -1;
    var at = insertChild(doc, pair, path[path.length - 1], value, null, bare);
    if (at < 0) { doc.lines = before; splice(doc, 0, 0, []); }
    return at;
  }

  /** The document root, wearing a pair's shape — ensurePath/insertChild both
   * walk a pair, and the root itself is not one. addDeclared() and
   * writeSectionEntry() already build this same { indent: -2, value:
   * doc.root, end: doc.root.end } object inline for the identical reason;
   * this is that object given a name so addRootNested/replaceRootNested
   * below (PLAN_84) do not need a third copy of it.
   */
  function rootPair(doc) {
    return doc.root && doc.root.kind === 'map'
           ? { indent: -2, value: doc.root, end: doc.root.end } : null;
  }

  /**
   * addNested's sibling resolving against the document root rather than a
   * service — PLAN_84 phase 1. Nothing before this could write a top-level
   * x-unraid key at all: the description, category, author and
   * documentation link have nowhere to go until one exists. Same
   * snapshot-and-rollback, same "level is scalar/opaque/sealed -> refuse"
   * guard as addNested/addDeclNested, and the same placeholder retraction for
   * a direct child of x-unraid.
   *
   * Refuses outright when the root has no x-unraid: block yet, rather than
   * creating one here: a fresh block has to land ahead of services:, which
   * only the placeholder writer knows how to do (PLAN_84 phase 4). Creating
   * it in the wrong place — at the end of the file, behind everything it is
   * meant to describe — would be a worse failure than refusing.
   */
  function addRootNested(doc, form, path, value, bare) {
    if (!doc.root || doc.root.kind !== 'map' || !doc.root.pairs['x-unraid']) return -1;
    var before = doc.lines.slice();
    var pair = ensurePath(doc, function () { return rootPair(doc); }, path.slice(0, -1));
    if (!pair || (pair.value && pair.value.kind !== 'map')) return -1;
    var at = insertChild(doc, pair, path[path.length - 1], value, null, bare);
    if (at < 0) { doc.lines = before; splice(doc, 0, 0, []); }
    // Direct child of x-unraid: placeholder lives in the block just written.
    else if (path.length === 2 && path[0] === 'x-unraid') {
      var fresh = ensurePath(doc, function () { return rootPair(doc); }, path.slice(0, -1));
      if (fresh) removePlaceholder(doc, fresh, path[path.length - 1]);
    }
    // One level deeper still: the placeholder comment is nested inside the
    // OUTER x-unraid block's text, not the inner block this call created —
    // see removePlaceholder's `inner` note and addNested's matching branch.
    else if (path.length === 3 && path[0] === 'x-unraid') {
      var outer = ensurePath(doc, function () { return rootPair(doc); }, path.slice(0, 1));
      if (outer) removePlaceholder(doc, outer, path[2], true);
    }
    return at;
  }

  /**
   * Shared body for replaceNested/replaceRootNested (PLAN_84 phase 1b) — the
   * in-place value writer the form's own presentation fields never needed
   * until now (project, author, description and category are not form
   * fields at all, so the ordinary setPart()/writeScalar() path can never
   * reach them). `getPair` is the same seam ensurePath already takes, so
   * this needs no service/root variant of its own.
   *
   * Requires the key to already exist and hold a plain scalar — refuses
   * (false) on an absent leaf, or on anything the parser could not treat as
   * an ordinary value (a map/seq in its place, or an anchor, alias or flow
   * value it had to seal): writing over any of those is exactly the
   * corruption the rest of this file exists to prevent. writeScalar() itself
   * carries the stale-spot guard (spotStale()) and sets doc.staleWrite, so a
   * file that moved underneath this since it was read is refused there, with
   * the caller able to tell that refusal apart from this one.
   *
   * One opaque shape is let through despite that: a block scalar (`key: |` /
   * `key: >`). Its start/end mark its whole extent exactly, so replacing it
   * loses nothing but the text the person chose to replace — unlike an
   * anchor or alias, where a rewrite can change what a DIFFERENT part of the
   * file resolves to. Every other opaque reason stays refused below.
   */
  function replaceScalarAt(doc, getPair, path, value) {
    var pair = getPair();
    for (var i = 0; pair && i < path.length - 1; i++) {
      var map = pair.value && pair.value.kind === 'map' ? pair.value : null;
      pair = map ? map.pairs[path[i]] : null;
    }
    var parent = pair && pair.value && pair.value.kind === 'map' ? pair.value : null;
    var leaf = parent ? parent.pairs[path[path.length - 1]] : null;
    if (!leaf || !leaf.value) return false;

    if (leaf.value.kind === 'opaque' && leaf.value.reason === 'block-scalar') {
      return replaceBlockScalarAt(doc, leaf, value);
    }
    if (leaf.value.kind !== 'scalar') return false;

    // Preserve the line's existing quoting style. emitScalar() only ever
    // refuses a value for carrying a line break — checked before it looks at
    // style at all — so there is no style mismatch a 'plain' retry could
    // rescue; none is attempted.
    return writeScalar(doc, scalarSpot(leaf.value), value, leaf.value.style);
  }

  // Collapses a `key: |`/`key: >` block (leaf.value.start..end, both line
  // indices) down to one `key: value` line at the key's own indent. 'plain'
  // is the same style a brand-new value gets from insertChild — there is no
  // existing single line here whose quoting could be preserved instead.
  function replaceBlockScalarAt(doc, leaf, value) {
    var raw = emitScalar(value, 'plain', false);
    if (raw === null) return false;

    var v = leaf.value;
    // spotStale()'s idea, sized for a multi-line span rather than one line:
    // refuse before touching doc.lines if the block's own text has moved
    // since it was read, the same "precondition not postcondition" reason.
    var stale = doc.lines.slice(v.start, v.end).join('\n') !== v.raw;
    doc.staleWrite = stale;
    if (stale) return false;

    // A comment sitting after the block indicator ("overview: |  # blurb")
    // annotates the key, not the text being replaced, so it travels — the
    // ordinary single-line path keeps such a comment (writeScalar preserves
    // the rest of the line), and losing it only here would make which writer
    // ran decide whether an author's note survived.
    var tail = /^\s*(?:"(?:[^"\\]|\\.)*"|'(?:[^']|'')*'|[^:]+):\s*[|>][+-]?\d*(\s+#.*)$/
                 .exec(doc.lines[v.start]);

    splice(doc, v.start, v.end - v.start,
           [pad(leaf.indent) + leaf.keyRaw + ': ' + raw + (tail ? tail[1] : '')]);
    return true;
  }

  /** replaceScalarAt against a service's own x-unraid block. */
  function replaceNested(doc, form, service, path, value) {
    return replaceScalarAt(doc, function () { return serviceMapOf(doc, service); }, path, value);
  }

  /** replaceScalarAt against the document root's x-unraid block. */
  function replaceRootNested(doc, form, path, value) {
    return replaceScalarAt(doc, function () { return rootPair(doc); }, path, value);
  }

  /**
   * Appends a note to the comment already on one scalar's line, keeping
   * whatever was there ahead of it, rather than replacing it — PLAN_146,
   * for recording where a pasted icon address came from once its picture is
   * copied into the stack. Unlike setComment() (the env-var note field with
   * its -!S/-!R markers) this writes a plain "# ..." comment and works from
   * the same path walk as replaceScalarAt() rather than a form field, since
   * the background icon sweep that calls it has no form to hand.
   *
   * Refuses (false) on an absent leaf, one that is not a plain scalar, or a
   * line that has moved since it was read (spotStale()). A comment that
   * already holds exactly this note is left as it is.
   */
  function appendComment(doc, getPair, path, note) {
    var pair = getPair();
    for (var i = 0; pair && i < path.length - 1; i++) {
      var map = pair.value && pair.value.kind === 'map' ? pair.value : null;
      pair = map ? map.pairs[path[i]] : null;
    }
    var parent = pair && pair.value && pair.value.kind === 'map' ? pair.value : null;
    var leaf = parent ? parent.pairs[path[path.length - 1]] : null;
    if (!leaf || !leaf.value || leaf.value.kind !== 'scalar') return false;

    var at = commentSpot(leaf.value, doc.lines);
    if (!at || spotStale(doc, at)) return false;

    // Whatever was already on the line — pad and all — rides ahead of the
    // new note untouched; only a genuinely empty tail falls back to the
    // spot's own default pad.
    var existing = at.text.replace(/[ \t]+$/, '');
    // Already carrying exactly this note (a re-adopted line that still has
    // its "was <address>" from last time): nothing to add, and not a refusal.
    var have = existing.indexOf('# ' + note);
    if (have !== -1 && /^(\s|$)/.test(existing.slice(have + note.length + 2))) return true;
    var suffix = (existing ? '  ' : (at.pad || '  ')) + '# ' + note;

    var line = doc.lines[at.line];
    doc.lines[at.line] = line.slice(0, at.col) + existing + suffix;
    splice(doc, 0, 0, []);
    return true;
  }

  /** appendComment against a service's own x-unraid block. */
  function appendNestedComment(doc, form, service, path, note) {
    return appendComment(doc, function () { return serviceMapOf(doc, service); }, path, note);
  }

  // Builds the canonical flow-list text for healthcheck.test — the one shape
  // writeTest() ever writes, whatever shape the file used before. Every
  // element is JSON-encoded rather than run through emitScalar: emitScalar's
  // quoting rules are for a plain compose value, not for one argv element
  // inside a flow list, and JSON.stringify gets a double quote, a backslash
  // or a '#' inside the command right by construction. Returns null for a
  // 'cmd' mode whose command has nothing splittable in it, so writeTest never
  // writes an empty CMD list.
  function buildTestBody(mode, command) {
    var els;
    if (mode === 'none') els = ['NONE'];
    else if (mode === 'shell') els = ['CMD-SHELL', String(command)];
    else if (mode === 'cmd') {
      var argv = splitQuoted(String(command), SEP_WS);
      if (!argv || !argv.length) return null;
      els = ['CMD'].concat(argv);
    } else return null;

    return '[' + els.map(function (e) { return JSON.stringify(e); }).join(', ') + ']';
  }

  // The trailing "# ..." on an existing test: line, whatever shape it is
  // written in, so writeTest() can carry it over onto the replacement line.
  // A plain scalar and a block seq's last item both parsed their comment
  // already; a sealed flow node has not, so its own raw text (which is the
  // whole "test: [...]" line) is searched the same way splitComment() finds
  // any other trailing comment.
  function testTrailingComment(pair) {
    var v = pair.value;
    if (!v) return '';
    if (v.kind === 'scalar') return v.comment || '';
    if (v.kind === 'seq' && v.items.length) return v.items[v.items.length - 1].comment || '';
    if (typeof v.raw === 'string' && v.raw) {
      return splitComment(v.raw.split('\n').pop()).comment || '';
    }
    return '';
  }

  // Replaces healthcheck.test wholesale with the canonical flow form —
  // ["CMD-SHELL", "…"], ["CMD", …], or ["NONE"] — creating healthcheck: and/or
  // test: first when neither exists yet. This is the one write in the whole
  // model that knowingly reformats a line the file's author wrote rather than
  // editing only the span someone typed into (see the section comment above
  // readTest()) — the honest cost is losing that one line's own spacing and
  // quote style, which PLAN_7.md judges smaller than teaching the parser to
  // open a flow sequence safely.
  //
  // Returns false when healthcheck: is sealed (an anchor, alias or flow map)
  // or the pair cannot be located even after trying to create it.
  function writeTest(doc, form, service, mode, command) {
    var body = buildTestBody(mode, command);
    if (body === null) return false;

    var svc = serviceMapOf(doc, service);
    if (!svc) return false;
    var hc = svc.value.pairs['healthcheck'];
    if (hc && hc.value && hc.value.kind !== 'map') return false;

    var testPair = hc && hc.value ? hc.value.pairs['test'] : null;
    var comment = testPair ? testTrailingComment(testPair) : '';

    if (!testPair) {
      // A bare "test:" placeholder, via the same nested-insert addNested
      // already uses for every other absent leaf — creating healthcheck:
      // with it when neither exists yet. splice() re-parses, so the pair has
      // to be re-read from doc rather than reused once this returns.
      if (addNested(doc, form, service, ['healthcheck', 'test'], null) < 0) return false;
      svc = serviceMapOf(doc, service);
      hc = svc && svc.value ? svc.value.pairs['healthcheck'] : null;
      testPair = hc && hc.value ? hc.value.pairs['test'] : null;
      if (!testPair) return false;
    }

    var line = pad(testPair.indent) + 'test: ' + body + comment;
    splice(doc, testPair.start, testPair.end - testPair.start, [line]);
    return true;
  }

  // Removes the span [from, to), first collapsing a blank line on each side
  // down to one — taking a whole block out of a file that separates its
  // blocks with blank lines otherwise leaves two blanks where there was one,
  // or a stray blank at the end when the block was last. Only collapses when
  // there is genuinely a blank on both sides, so one the user put there on
  // purpose is never the one that goes. Shared by removeItem, removeDeclared
  // and removeKey, which all remove a whole block the same way.
  function spliceBlock(doc, from, to) {
    if (from > 0 &&
        (doc.lines[from - 1] || '').trim() === '' &&
        (doc.lines[to] || '').trim() === '') {
      from--;
    }
    splice(doc, from, to - from, []);
  }

  /**
   * Remove one entry, and the list's key with it when it was the only one.
   * Returns false when the entry is sealed and cannot safely be touched.
   */
  function removeItem(doc, form, id) {
    var f = fieldById(form, id);
    if (!f || !f.range) return false;

    // A long-form dependency's name is a map key under depends_on:, not a
    // list entry, so it goes through removeKey instead of the list-key walk
    // below — which already collapses depends_on: itself away when this was
    // the only dependency left, the same rule every other whole-block removal
    // in this file follows.
    if (f.binder === 'depends') {
      return removeKey(doc, form, f.service, ['depends_on', f.target.slice('depends_on.'.length)]);
    }

    var key = f.listKey || LIST_KEY[f.binder];
    if (!key) return false;                     // a plain setting is not a list

    var svc = serviceMapOf(doc, f.service);
    if (!svc) return false;

    var pair = svc.value.pairs[key];
    if (!pair || !pair.value || pair.value.kind === 'opaque') return false;

    var v = pair.value;
    var count = v.kind === 'seq' ? v.items.length
              : v.kind === 'map' ? v.keys.length : 0;
    if (!count) return false;

    // The last entry takes its key with it. Not tidiness: "ports:" with
    // nothing under it is null, and compose refuses to read the file.
    if (count === 1) {
      spliceBlock(doc, pair.leadStart, pair.end);
      return true;
    }

    // range.start is the entry's leadStart, so it takes its own description
    // comment along rather than orphaning it above the next entry.
    splice(doc, f.range.start, f.range.end - f.range.start, []);
    return true;
  }

  /**
   * Move one entry inside a service's list to a new position — the model
   * side of dragging a port row. `from` and `to` are 0-based indices into
   * the sequence; the entry currently at `from` ends up at index `to` of the
   * resulting list, the same "remove then insert-at-to" convention
   * Array.prototype.splice itself uses for a move.
   *
   * Moves `leadStart..end` as one span, the same one removeItem already
   * trusts to be the whole entry: leadStart has walked back over any
   * standalone comment sitting directly above the item, and a trailing "#…"
   * on the item's own line is inside its own last line, so both travel with
   * it rather than being orphaned. A blank line between entries sits outside
   * every item's span, so it is never part of what moves and the file's own
   * spacing is left exactly where the user put it.
   *
   * Refuses, changing nothing, the moment anything sealed sits anywhere in
   * the list — an anchor, an alias, a merge key, a flow list, a block
   * scalar, anything else the parser could not confidently read — not only
   * in the entry being moved. An anchor and the alias pointing at it can
   * both live in the same list, and reordering around that pair is exactly
   * the case a move that only checked the two entries touched would get
   * wrong. Same all-or-nothing posture as promoteNetworksList.
   *
   * `from === to`, or either index out of range, is a no-op success that
   * writes nothing — there is nothing here worth refusing.
   *
   * -> { ok: true }
   * -> { ok: false, error: '<what to do next>' }
   */
  function moveItem(doc, form, service, listKey, from, to) {
    var svc = serviceMapOf(doc, service);
    var pair = svc && svc.value.pairs[listKey];
    var v = pair ? pair.value : null;
    if (!v || v.kind !== 'seq') {
      return { ok: false, error: 'There is no list here to reorder.' };
    }

    var n = v.items.length;
    if (from === to || from < 0 || from >= n || to < 0 || to >= n) {
      return { ok: true };
    }

    for (var i = 0; i < doc.sealed.length; i++) {
      var s = doc.sealed[i];
      if (s.start < v.end && s.end > v.start) {
        return { ok: false, error: 'One of these entries cannot be moved, because ' + lockReason(s.reason) + '.' };
      }
    }

    var moving = v.items[from];
    var block = doc.lines.slice(moving.leadStart, moving.end);

    splice(doc, moving.leadStart, moving.end - moving.leadStart, []);

    // The removal shifted every line at or after the moved block up by the
    // block's own length, so the target has to be re-read fresh off the
    // re-parsed document rather than reused — reusing the old leadStart is
    // the classic off-by-one this kind of move gets wrong when the entry
    // travels downwards.
    svc = serviceMapOf(doc, service);
    pair = svc.value.pairs[listKey];
    v = pair.value;

    var rest = v.items;
    var insertAt = to < rest.length ? rest[to].leadStart : v.end;

    splice(doc, insertAt, 0, block);
    return { ok: true };
  }

  /* =====================================================================
   * PLAN_67 steps 1-3: laying a whole file into the house order
   * ===================================================================== */

  // leadOf() (used everywhere else) claims a comment run above a key when it
  // is AT LEAST as indented as the key — correct for its callers, which walk
  // outward from one key and want a deeper, nested comment to travel with a
  // shallower one above it. Under a full reorder of a scope's keys that
  // rule is a silent corruption: a note sitting at the end of one key's block
  // gets claimed by whatever key comes next merely because it is indented no
  // shallower, and moving that next key carries the note away from what it
  // annotates. At the TOP level the same rule's test is "at least zero",
  // which is always true, so the hazard is unbounded there — a comment
  // stranded mid-service would be claimed by the next TOP-level key and
  // leave the service entirely the moment that key moves. tidy() therefore
  // needs its own, stricter version — indent must match exactly — kept
  // local rather than changing leadOf() itself, which every other caller
  // still needs as it is.
  function tidyLeadStart(lines, at, indent) {
    var i = at - 1;
    while (i >= 0) {
      var c = classify(lines[i], i);
      if (c.kind !== 'comment' || c.indent !== indent) break;
      i--;
    }
    return i + 1;
  }

  // Whether `line` is blank, by the same test the parser's own classify()
  // uses — kept as a one-liner here because the blank-line pass (step 3)
  // asks it of a single already-known line, never a whole document.
  function isBlankLine(line) {
    return classify(line, 0).kind === 'blank';
  }

  // Whether a pair's value is a '|+' or '>+' block scalar — the "keep"
  // chomping indicator, the one case where the trailing blank lines a span
  // deliberately excludes (see blockEnd()) are actually part of the value's
  // own text. Moving the span without them would silently shorten the
  // string, so tidy() refuses the whole scope rather than risk it.
  function keepChompScalar(doc, pair) {
    if (!pair.value || pair.value.kind !== 'opaque' || pair.value.reason !== 'block-scalar') return false;
    var line = doc.lines[pair.start];
    var idx = line.indexOf(':', pair.indent + pair.keyRaw.length);
    if (idx < 0) return false;
    var m = /^\s*[|>]([+-]?\d*[+-]?)/.exec(line.slice(idx + 1));
    return !!(m && m[1].indexOf('+') >= 0);
  }

  // Whether inserting a fresh blank line right at document position `end`
  // would actually land INSIDE a '|+'/'>+' block scalar's own value, which
  // real YAML absorbs trailing blank lines into up to the next dedent —
  // even though blockEnd() (deliberately, see keepChompScalar() above)
  // excludes them from every span. A block scalar's own end propagates
  // unchanged through every enclosing map's `.end` for as long as it stays
  // the LAST key at each level, so checking `end` against doc.sealed catches
  // this however deep the value sits: a whole service, or even the whole
  // services: block, can end this way. Step 3 (blank lines) is the only
  // caller — step 1/2's own keepChompScalar refusal already stops such a
  // key from being reordered at all.
  function endsInKeepChomp(doc, end) {
    for (var s = 0; s < doc.sealed.length; s++) {
      var region = doc.sealed[s];
      if (region.end !== end || region.reason !== 'block-scalar') continue;
      var m = /:\s*[|>]([+-]?\d*[+-]?)/.exec(doc.lines[region.start]);
      if (m && m[1].indexOf('+') >= 0) return true;
    }
    return false;
  }

  // Is `b` the same multiset of lines as `a`? The building block for the
  // stronger whole-file check below — sorting turns "did every line survive,
  // exactly once" into a straight array comparison.
  function sameMultiset(a, b) {
    if (a.length !== b.length) return false;
    var sa = a.slice().sort(), sb = b.slice().sort();
    for (var i = 0; i < sa.length; i++) { if (sa[i] !== sb[i]) return false; }
    return true;
  }

  // The whole-file guard tidyLines() commits on. A plain sameMultiset would
  // reject step 3's one legitimate change — an ADDED blank line — so this
  // replaces it with a strictly STRONGER pair rather than a looser one:
  // every line that actually holds something must survive, unchanged in
  // count, exactly once; and blank lines may only ever increase in number,
  // never decrease. Nothing with content can be lost, duplicated or altered
  // either way.
  function sameNonBlankPermutation(a, b) {
    var na = a.filter(function (l) { return !isBlankLine(l); });
    var nb = b.filter(function (l) { return !isBlankLine(l); });
    if (!sameMultiset(na, nb)) return false;
    return (b.length - nb.length) >= (a.length - na.length);
  }

  // One map's direct children as the spans tidy() moves as whole blocks —
  // shared by every scope (a service's own keys, the file's top-level keys,
  // and the list of services itself) since the unit is always the same: a
  // key, its value, and the strict lead comment directly over it.
  function buildSpans(doc, mapNode) {
    var keys = mapNode.keys, spans = [];
    for (var i = 0; i < keys.length; i++) {
      var p = mapNode.pairs[keys[i]];
      spans.push({ key: keys[i], pair: p, start: tidyLeadStart(doc.lines, p.start, p.indent), end: p.end });
    }

    // A comment sitting AFTER a key's last child, indented deeper than the
    // key's own column, belongs to that block — rule 2 in CLAUDE.md: a
    // comment travels with what it annotates, and by indentation that block
    // is what it annotates. (A comment at the key's own column stays a lead
    // for whatever key comes next, as tidyLeadStart above already gives it.)
    // Without this, PLAN_117: the commented-out example meta_scaffold writes
    // under x-unraid sits deeper than x-unraid's own column but shallower
    // than nothing that follows it, so it belonged to no span at all and
    // tidy refused every scaffolded file on sight.
    //
    // Blanks between two such comments are absorbed along with them; a
    // trailing run of blanks with no further comment after it is left alone
    // — that gap belongs to the blank-line pass (step 3), not to this block.
    for (i = 0; i < spans.length; i++) {
      var limit = i + 1 < spans.length ? spans[i + 1].start : mapNode.end;
      var j = spans[i].end, lastComment = j;
      while (j < limit) {
        var c = classify(doc.lines[j], j);
        if (c.kind === 'blank') { j++; continue; }
        if (c.kind === 'comment' && c.indent > spans[i].pair.indent) { j++; lastComment = j; continue; }
        break;
      }
      spans[i].end = lastComment;
    }
    return spans;
  }

  // Works out the house order for one map's own direct children, or refuses
  // to touch them. Used for a service's keys (order: SERVICE_ORDER, pinned
  // '<<' first and 'x-unraid' last), for a file's top-level keys (order:
  // TOP_ORDER, no pins — x-unraid's place is already written into that
  // table), and for the list of services itself (order: its own current
  // keys, i.e. never actually reordered — see tidyLines(), which only calls
  // this on the services map to add blank-line gaps, step 3).
  //
  // Returns { changed: false } when nothing needs doing, { refusal:
  // '<sentence>' } when this scope cannot safely be touched, or
  // { changed: true, start, end, lines } holding the whole replacement span.
  // Never edits `doc` itself, and never reads content from `doc.lines` for
  // the lines it hands back — `sourceLines` (which may already carry an
  // inner scope's own reordering, same length as `doc.lines`) is what
  // actually gets sliced, so several scopes can be worked out against one
  // parse and stitched together before anything is committed.
  //
  // `sectionGaps`, when true, also adds a single blank line after any block
  // in the FINAL order that does not already end in one (step 3) — never
  // after the last block, and never where that would land inside a
  // keep-chomp value's own text (see endsInKeepChomp()). This is skipped for
  // a service's own keys: blank lines are a thing between whole SECTIONS —
  // top-level keys, or whole services — not between one key and the next
  // inside a single service.
  function layoutScope(doc, mapNode, order, pinFirst, pinLast, scopeName, sourceLines, sectionGaps) {
    var keys = mapNode.keys, i, s, region;
    if (!keys.length) return { changed: false };

    var spans = buildSpans(doc, mapNode);
    var totalStart = spans[0].start, totalEnd = mapNode.end;

    // Refusal: every non-blank line here must belong to exactly one span.
    // This is what turns the stricter lead-comment rule above from a silent
    // corruption into a visible "left this alone" — a comment the old rule
    // would have swallowed now shows up as an uncovered line — and it is
    // also what catches a duplicate key: the parser keeps the first pair and
    // discards the second, but the second's lines are still sitting in the
    // file, claimed by nothing.
    var covered = new Array(totalEnd - totalStart);
    for (i = 0; i < spans.length; i++) {
      for (var l = spans[i].start; l < spans[i].end; l++) covered[l - totalStart] = true;
    }
    for (l = totalStart; l < totalEnd; l++) {
      if (covered[l - totalStart]) continue;
      var stray = classify(doc.lines[l], l);
      if (stray.kind !== 'blank') {
        return { refusal: describeUncoveredLine(spans, mapNode, doc.lines[l], l, stray, scopeName) };
      }
    }

    // Refusal: a keep-chomped block scalar's trailing blank lines are part
    // of its value and a span's end excludes them — see keepChompScalar().
    for (i = 0; i < spans.length; i++) {
      if (keepChompScalar(doc, spans[i].pair)) {
        return { refusal: 'The "' + spans[i].key + '" value keeps its trailing blank lines as part of its text, so ' + scopeName + ' was left alone.' };
      }
    }

    // Which spans hold an anchor, alias or merge key anywhere inside them —
    // doc.sealed records every such region in the whole document, however
    // deeply nested, so this also catches one buried inside a list or a
    // nested map, not only a bare "key: &anchor value".
    var special = [];
    for (i = 0; i < spans.length; i++) {
      var hit = false;
      for (s = 0; s < doc.sealed.length; s++) {
        region = doc.sealed[s];
        if (region.start >= spans[i].start && region.end <= spans[i].end &&
            (region.reason === 'anchor' || region.reason === 'alias' || region.reason === 'merge')) {
          hit = true; break;
        }
      }
      if (hit) special.push(i);
    }

    // Refusal: belt and braces alongside the per-line coverage check above —
    // every sealed region overlapping this scope must sit entirely inside
    // one span, the same overlap moveItem() guards against. The coverage
    // check already proves this in the ordinary case; this is what catches
    // it even if a sealed region ever straddled two spans, which would mean
    // the span boundaries themselves could not be trusted.
    for (s = 0; s < doc.sealed.length; s++) {
      region = doc.sealed[s];
      if (region.start < totalEnd && region.end > totalStart) {
        var contained = false;
        for (i = 0; i < spans.length; i++) {
          if (region.start >= spans[i].start && region.end <= spans[i].end) { contained = true; break; }
        }
        if (!contained) {
          return { refusal: 'Something in ' + scopeName + ' could not be safely split into its own pieces, so it was left alone.' };
        }
      }
    }

    // The target order: `order`'s keys that are present, then any
    // unrecognised key keeping its own relative order, then pinFirst (if
    // given) pinned first and pinLast (if given) pinned last.
    var present = {}, used = {};
    for (i = 0; i < keys.length; i++) present[keys[i]] = true;
    var ordered = [];
    for (i = 0; i < order.length; i++) {
      if (present[order[i]]) { ordered.push(order[i]); used[order[i]] = true; }
    }
    for (i = 0; i < keys.length; i++) {
      var k = keys[i];
      if (k !== pinFirst && k !== pinLast && !used[k]) ordered.push(k);
    }
    if (pinFirst && present[pinFirst]) ordered.unshift(pinFirst);
    if (pinLast && present[pinLast]) ordered.push(pinLast);

    // Refusal: the planned order must not reverse two anchor/alias/merge
    // spans relative to each other. special[] was built walking the spans in
    // file order, so within it `a` always precedes `b` today; if the target
    // order puts `b` first, the two have crossed.
    if (special.length > 1) {
      var indexOf = {};
      for (i = 0; i < ordered.length; i++) indexOf[ordered[i]] = i;
      for (i = 0; i < special.length - 1; i++) {
        for (var j = i + 1; j < special.length; j++) {
          var a = spans[special[i]].key, b = spans[special[j]].key;
          if (indexOf[b] < indexOf[a]) {
            return { refusal: 'Reordering would change which comes first, "' + a + '" or "' + b +
                     '" — one may be a shared block the other reuses — so ' + scopeName + ' was left alone.' };
          }
        }
      }
    }

    // Each span's own trailing gap (already proved blank-only above) travels
    // with the span that precedes it, so relocating a key relocates the
    // blank line that used to sit under it too — nothing is added or
    // removed here, only carried along and (for sectionGaps) topped up.
    var blocks = {}, spanEnd = {};
    for (i = 0; i < spans.length; i++) {
      var to = i + 1 < spans.length ? spans[i + 1].start : totalEnd;
      blocks[spans[i].key] = sourceLines.slice(spans[i].start, to);
      spanEnd[spans[i].key] = spans[i].end;
    }

    var gapsAdded = false;
    if (sectionGaps) {
      for (i = 0; i < ordered.length - 1; i++) {
        var blk = blocks[ordered[i]];
        if (blk.length && isBlankLine(blk[blk.length - 1])) continue;      // already has a gap
        if (endsInKeepChomp(doc, spanEnd[ordered[i]])) continue;           // would land inside the value
        blk.push('');
        gapsAdded = true;
      }
    }

    var same = !gapsAdded;
    if (same) {
      for (i = 0; i < keys.length; i++) { if (ordered[i] !== keys[i]) { same = false; break; } }
    }
    if (same) return { changed: false };

    var out = [];
    for (i = 0; i < ordered.length; i++) out = out.concat(blocks[ordered[i]]);

    return { changed: true, start: totalStart, end: totalEnd, lines: out };
  }

  // Builds the refusal sentence for a line the spans above don't cover —
  // PLAN_117 step 4: naming a line number told Adrian nothing about what was
  // actually on it, so a real screenshot of it was needed to diagnose the
  // scaffold bug at all. Quotes the trimmed line and, where it can tell,
  // says what it is: the second copy of a key already read (the parser
  // keeps the first and discards the second, but its lines are still in the
  // file), or a comment nothing owns — named after the last key at this
  // scope that starts before it, if any.
  function describeUncoveredLine(spans, mapNode, line, l, cls, scopeName) {
    var trimmed = line.replace(/^\s+/, '').replace(/\s+$/, '');
    var quoted = '`' + trimmed + '`';
    var why;
    if (cls.kind === 'key' && mapNode.pairs[cls.key]) {
      why = 'repeats a setting already given above it';
    } else if (cls.kind === 'comment') {
      var owner = null;
      for (var i = 0; i < spans.length; i++) {
        if (spans[i].start <= l) owner = spans[i].key; else break;
      }
      why = 'is a comment' + (owner ? ' indented under ' + owner : '') +
            ', but it follows nothing that could own it';
    } else {
      why = 'is not part of any setting here';
    }
    return 'Line ' + (l + 1) + ' (' + quoted + ') ' + why + ', so ' + scopeName + ' was left alone.';
  }

  function layoutService(doc, svcMap) {
    return layoutScope(doc, svcMap, SERVICE_ORDER, '<<', 'x-unraid', 'this service', doc.lines, false);
  }

  // PLAN_67 step 2. Top-level keys are pinned nowhere (see TOP_ORDER's own
  // comment) — the whole document root is one scope, laid out the same way
  // a service's keys are, and blank-line gaps between top-level sections
  // (step 3) are added in the same pass.
  function layoutTop(doc, sourceLines) {
    return layoutScope(doc, doc.root, TOP_ORDER, null, null, 'the top of this file', sourceLines, true);
  }

  // Applies a set of non-overlapping {start,end,lines} replacements (sorted
  // by start) to `lines`, splicing each region out and the replacement in.
  // Shared by tidyLines()'s per-service pass (several replacements at once)
  // and its top-level/services-gap passes (always exactly one).
  function applyReplacements(lines, replacements) {
    if (!replacements.length) return lines;
    replacements = replacements.slice().sort(function (a, b) { return a.start - b.start; });
    var out = [], pos = 0, r;
    for (var i = 0; i < replacements.length; i++) {
      r = replacements[i];
      while (pos < r.start) { out.push(lines[pos]); pos++; }
      out = out.concat(r.lines);
      pos = r.end;
    }
    while (pos < lines.length) { out.push(lines[pos]); pos++; }
    return out;
  }

  /**
   * Lays one file's compose keys into the house order (PLAN_67 steps 1-3):
   * a service's own keys, the file's top-level keys, and a single blank
   * line added between sections and between services wherever one is
   * missing. A pure function: takes the file's text, returns what the
   * tidied text would be, and never writes anything itself — the caller
   * decides whether to save it.
   *
   * Never throws, whatever the input, including '', null or a file that is
   * nothing but comments — a crash here would leave the caller not knowing
   * whether anything had changed, which is worse than a refusal.
   *
   * Refuses per scope, and the whole file when the parser itself could not
   * read it — see layoutScope() above for what each refusal means. A
   * refusal changes nothing for that scope: when everything refuses,
   * `changed` is false and `text` is the input back byte for byte.
   *
   * -> { text: <string>, changed: <bool>, refusals: [{ scope, why }] }
   */
  function tidy(text) {
    var input = String(text == null ? '' : text);
    try {
      return tidyLines(input);
    } catch (e) {
      return { text: input, changed: false,
               refusals: [{ scope: 'file', why: 'Something unexpected stopped this file being checked, so nothing was changed.' }] };
    }
  }

  function tidyLines(input) {
    var doc = parse(input);

    // Any region of the file failing to parse means reordering around it is
    // guessing, so the whole file refuses rather than one scope. unreadTail
    // is the parser's own "stopped partway through" signal (see the comment
    // above it in parse()); a root that never became a map at all is the
    // same situation caught one step earlier — the whole-file seals for tab
    // indentation, a YAML directive, or more than one document.
    if (!doc.root || doc.root.kind !== 'map' || doc.unreadTail) {
      return { text: input, changed: false,
               refusals: [{ scope: 'file', why: 'Part of this file could not be read, so nothing was reordered.' }] };
    }

    var refusals = [], replacements = [], i;

    // ---- step 1: each service's own keys -----------------------------
    var servicesMap = servicesMapOf(doc);
    if (servicesMap && servicesMap.keys.length) {
      for (i = 0; i < servicesMap.keys.length; i++) {
        var name = servicesMap.keys[i];
        var svcMap = servicesMap.pairs[name].value;
        if (!svcMap || svcMap.kind !== 'map' || !svcMap.keys.length) continue;

        var result = layoutService(doc, svcMap);
        if (result.refusal) {
          refusals.push({ scope: 'service:' + name, why: result.refusal });
        } else if (result.changed) {
          replacements.push({ start: result.start, end: result.end, lines: result.lines });
        }
      }
    }

    var stage1 = applyReplacements(doc.lines, replacements);

    // ---- step 2: the file's own top-level keys, plus top-section gaps --
    // Reads structure off the ORIGINAL doc (positions there are still valid
    // — step 1 only reorders lines WITHIN one service, never changing the
    // total line count) but slices actual content off `stage1`, so a
    // service's own reordering rides along inside whichever block "services:"
    // ends up being.
    var topResult = layoutTop(doc, stage1);
    var stage2 = stage1, topChanged = false;
    if (topResult.refusal) {
      refusals.push({ scope: 'file-top', why: topResult.refusal });
    } else if (topResult.changed) {
      stage2 = stage1.slice(0, topResult.start).concat(topResult.lines, stage1.slice(topResult.end));
      topChanged = true;
    }

    // ---- step 3 (second half): gaps between services -------------------
    // Adding a top-section gap can change the total line count, so anything
    // computed against the ORIGINAL doc's positions is no longer trustworthy
    // once that has happened — hence the fresh parse here, exactly the
    // "every mutation ends in a re-parse" rule splice() itself follows.
    // Passing the services map's OWN current keys as its "order" table means
    // layoutScope never actually reorders anything here (services are never
    // reordered relative to each other) — it is only reused for the refusal
    // checks and the blank-gap logic that already exist on it.
    var stage3 = stage2, gapsChanged = false;
    var doc2 = parse(doc.bom + stage2.join('\n'));
    if (doc2.root && doc2.root.kind === 'map' && !doc2.unreadTail) {
      var svcMap2 = servicesMapOf(doc2);
      if (svcMap2 && svcMap2.keys.length > 1) {
        var gapResult = layoutScope(doc2, svcMap2, svcMap2.keys, null, null, 'the services list', stage2, true);
        if (gapResult.changed) {
          stage3 = stage2.slice(0, gapResult.start).concat(gapResult.lines, stage2.slice(gapResult.end));
          gapsChanged = true;
        }
        // A refusal here is not surfaced as its own scope: it can only mean
        // the services map's own structure is untrustworthy in some way step
        // 1 did not already catch, and skipping the gap pass is enough to
        // honour "a refusal changes nothing" — there is no reordering on the
        // line for this call to refuse in the first place.
      }
    }

    if (!replacements.length && !topChanged && !gapsChanged) {
      return { text: input, changed: false, refusals: refusals };
    }

    // Validate before committing (PLAN_67: one splice, not many). Every
    // scope was checked on its own above, but a candidate assembled from
    // several of them is either safe as a whole or not trusted at all —
    // there is nothing sensible to roll back to partway through, since
    // splice() re-parses and replaces the tree wholesale.
    if (!sameNonBlankPermutation(doc.lines, stage3)) {
      return { text: input, changed: false,
               refusals: [{ scope: 'file', why: 'The reordered file did not check out line for line, so nothing was changed.' }] };
    }
    var check = parse(doc.bom + stage3.join('\n'));
    if (!check.root || check.root.kind !== 'map' || check.unreadTail ||
        check.warnings.length > doc.warnings.length || check.sealed.length > doc.sealed.length) {
      return { text: input, changed: false,
               refusals: [{ scope: 'file', why: 'The reordered file did not read back the same way, so nothing was changed.' }] };
    }

    splice(doc, 0, doc.lines.length, stage3);
    return { text: serialise(doc), changed: true, refusals: refusals };
  }

  /**
   * Declares a name under the top-level <kind>: block — networks, volumes,
   * secrets or configs — creating the block (plus this, its first child) at
   * the end of the document when it is not there yet, since that is where
   * compose files conventionally put these: after services:.
   *
   * Returns the inserted line, or -1 when the block is written in a way this
   * parser cannot add to (an alias, a flow map).
   */
  function addDeclared(doc, kind, name) {
    if (!doc.root || doc.root.kind !== 'map') return -1;

    var block = doc.root.pairs[kind];
    if (block) {
      if (block.value && block.value.kind !== 'map') return -1;
      var existing = block.value ? block.value.keys : [];
      return insertChild(doc, block, freeName(existing, name), null);
    }

    // No block yet: insert it via the same primitive, treating the document
    // root as a pair's value with an imaginary indent of -2 so the new
    // top-level key lands at indent 0 — then insert its first child the same
    // way, one level deeper. The re-parse inside the first call means
    // doc.root.pairs[kind] must be re-read afterwards rather than reused.
    var rootPair = { indent: -2, value: doc.root, end: doc.root.end };
    if (insertChild(doc, rootPair, kind, null, 'x-unraid') < 0) return -1;
    return insertChild(doc, doc.root.pairs[kind], name, null);
  }

  /**
   * Declares a whole network the file references but never defines — the fix
   * behind the "Add it to this file" button next to an undeclared network's
   * advice (see the declareMissing flag set alongside that advice). Written
   * as `external: true` rather than a bare key: on Unraid the network being
   * joined (br0.2 and the like) is one Unraid itself already made, so the
   * file has to say "this already exists, do not create it" — a bare key
   * tells compose to create its own network under that name instead, which
   * is a second, different network with a mangled name, not the one the
   * service actually joins.
   *
   * Refuses (returns -1, writing nothing) when the networks: block is
   * written in a way this parser cannot add to, or when `name` is already
   * declared — checked explicitly rather than left to addDeclared's own
   * freeName(), which would silently declare "name-2" and leave the original
   * reference still dangling.
   *
   * The name comes off whatever the service's own row says, so it is checked
   * against the same shape every other declaration name is: insertChild
   * writes a key verbatim with no quoting, so a name carrying a colon would
   * be written as two keys and the re-parse would not find the entry back.
   *
   * Returns the declaration key's own line number.
   */
  function declareNetwork(doc, name) {
    if (!name || !SERVICE_NAME_RE.test(name)) return -1;
    if (!doc.root || doc.root.kind !== 'map') return -1;

    var block = doc.root.pairs['networks'];
    if (block && block.value) {
      if (block.value.kind !== 'map') return -1;
      if (block.value.keys.indexOf(name) >= 0) return -1;
    }

    var line = addDeclared(doc, 'networks', name);
    if (line < 0) return -1;

    // addDeclared's insert re-parses the document, so a pair read before
    // that call is stale (addDeclared's own comment says the same about
    // doc.root.pairs[kind]) — re-read the fresh one to hang external: off.
    // A bare "name:" is already valid compose (compose creates it with
    // defaults), so a failure here is a bug rather than a user error, and
    // the file stays loadable either way — return the declaration's own
    // line regardless of whether this second write succeeds.
    var netPair = doc.root.pairs['networks'].value.pairs[name];
    if (netPair) insertChild(doc, netPair, 'external', 'true', null, true);
    return line;
  }

  /**
   * PLAN_64 phase C: switches a service from joining networks to a
   * network_mode (host, none, or sharing another service/container) in one
   * move — compose refuses a service holding both keys, so this never
   * leaves one written without the other. Whatever the service's own
   * networks: block held is kept, verbatim and whole, under the service's
   * own x-unraid.network_stash — not read as values and rebuilt, the same
   * "capture the raw lines" posture stashSection already takes, because a
   * fixed IP or a hand-written comment on one entry has nowhere else to
   * live if this rewrote the list itself. restoreNetworkStash below is the
   * way back.
   *
   * Refuses, changing nothing, when networks: is written in a way this
   * parser cannot safely lift out whole (sealed, opaque — an anchor, a flow
   * list) or when the x-unraid block cannot be added to; either refusal is
   * reported rather than guessed past, the same posture every other
   * structural writer in this file takes.
   *
   * `form` is accepted for symmetry with every other writer here but never
   * read — every position below comes from a fresh serviceMapOf(doc, ...),
   * which is what keeps this safe to call without rebuilding the form in
   * between (see PLAN_66's account of the bug this avoids).
   *
   * -> { ok: true }
   * -> { ok: false, error: '<what to do next>' }
   */
  function setNetworkMode(doc, form, service, mode) {
    var svc = serviceMapOf(doc, service);
    if (!svc) return { ok: false, error: 'That service could not be found — reopen the stack and try again.' };

    var pair = svc.value.pairs['networks'];
    var stash = null;
    if (pair) {
      if (!pair.value || pair.value.kind === 'opaque') {
        return { ok: false, error: 'That list is written in a way the form cannot move — remove it in the Compose view instead.' };
      }
      // The key it sat after, so restoring puts it back where it was rather
      // than at the end of the service. Ordering is part of what a write-back
      // has to preserve, and a set-aside whose whole purpose is to lose
      // nothing must not quietly reorder someone's file instead. '' means it
      // was the service's first key.
      var at = svc.value.keys.indexOf('networks');
      stash = { after: at > 0 ? svc.value.keys[at - 1] : '',
                lines: doc.lines.slice(pair.leadStart, pair.end) };
    }

    if (stash) {
      if (addNested(doc, form, service, ['x-unraid', 'network_stash'], JSON.stringify(stash)) < 0) {
        return { ok: false, error: 'The x-unraid block in this file is written in a way the form cannot add to — set this up in the Compose view instead.' };
      }
      if (!removeKey(doc, form, service, ['networks'])) {
        // The stash write above already landed — take it back rather than
        // leave a copy sitting beside the block it was meant to replace.
        removeKey(doc, form, service, ['x-unraid', 'network_stash']);
        return { ok: false, error: 'That list is written in a way the form cannot move — remove it in the Compose view instead.' };
      }
    }

    svc = serviceMapOf(doc, service);            // stale after either write above
    var modePair = svc.value.pairs['network_mode'];
    if (modePair && modePair.value && modePair.value.kind === 'scalar') {
      if (!writeScalar(doc, scalarSpot(modePair.value), mode, 'plain')) {
        return { ok: false, error: 'That value cannot be written as it stands — edit it in the Compose view instead.' };
      }
    } else if (modePair) {
      return { ok: false, error: 'network_mode is written in a way the form cannot change — edit it in the Compose view instead.' };
    } else if (insertChild(doc, svc, 'network_mode', mode, 'x-unraid') < 0) {
      return { ok: false, error: 'That could not be written — edit it in the Compose view instead.' };
    }

    return { ok: true };
  }

  /**
   * Whether a set of stashed lines still looks like the one block it claims
   * to be, shared by both writers that splice stashed lines back verbatim
   * (network_stash and sections). Never throws — this runs on hand-editable
   * data on every render path, and a check that can itself blow up the page
   * is worse than the thing it is guarding against.
   *
   * `expectKey` names the key the block's first real line must be (e.g.
   * 'networks'), or null/omitted to accept any single mapping key — a
   * section entry's stored first line is whichever key was outermost when
   * it was emptied, which is not always the last segment of the entry's own
   * path, so it cannot be predicted the way network_stash's key can.
   *
   * The check that actually matters is the embedded-newline one: the
   * document is `doc.lines.join('\n')` on the way out, so one array element
   * holding its own newline becomes several real lines at whatever column
   * its text says — including column zero, which is how a stashed "line"
   * can close the current service and open a new one. Everything else here
   * (tabs, one key at the base indent, deeper indent after it, a size cap)
   * only matters once that hole is shut.
   *
   * `wantIndent`, when given, requires the key line to sit at exactly that
   * column. network_stash splices its lines back at the indentation they
   * were stored with, so a stash whose indent no longer matches the service
   * lands mid-file and orphans everything below it — proved to mangle a
   * file even with every other check above passing. Sections do not pass
   * this: they store their lines with the indent stripped and re-pad on the
   * way back, so their base indent is 0 by construction.
   */
  function stashLinesOk(lines, expectKey, wantIndent) {
    try {
      if (!Array.isArray(lines) || lines.length < 1 || lines.length > 200) return false;

      var total = 0, i;
      for (i = 0; i < lines.length; i++) {
        var l = lines[i];
        if (typeof l !== 'string') return false;
        if (l.indexOf('\n') >= 0 || l.indexOf('\r') >= 0) return false;
        total += l.length;
        if (total > 20000) return false;
        var lead = l.match(/^[ \t]*/)[0];
        if (lead.indexOf('\t') >= 0) return false;
      }

      var keyRe = new RegExp('^(\\s*)(?:' +
        (expectKey ? expectKey.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') : '[^\\s#][^:]*') +
        ')\\s*:(\\s.*)?$');

      var keyIdx = -1, baseIndent = -1;
      for (i = 0; i < lines.length; i++) {
        if (/^\s*$/.test(lines[i]) || /^\s*#/.test(lines[i])) continue;
        var m = lines[i].match(keyRe);
        if (!m) return false;
        keyIdx = i;
        baseIndent = m[1].length;
        break;
      }
      if (keyIdx < 0) return false;
      if (typeof wantIndent === 'number' && baseIndent !== wantIndent) return false;

      // Nothing before the key line but blanks and comments (its own
      // attached leading comments, which the capture deliberately keeps).
      for (i = 0; i < keyIdx; i++) {
        if (!/^\s*$/.test(lines[i]) && !/^\s*#/.test(lines[i])) return false;
      }

      // Everything after must sit strictly deeper than the key line — a
      // comment included, since one at the base indent would attach to
      // whatever follows rather than to this block.
      for (i = keyIdx + 1; i < lines.length; i++) {
        if (/^\s*$/.test(lines[i])) continue;
        var thisIndent = lines[i].match(/^\s*/)[0].length;
        if (thisIndent <= baseIndent) return false;
      }

      return true;
    } catch (e) {
      return false;
    }
  }

  /**
   * Reads back what setNetworkMode above stashed for one service, validated
   * the same way restoreNetworkStash validates before actually writing —
   * shared rather than copied so the note stacks.js shows beneath a
   * network_mode row can never claim a stash restoreNetworkStash would
   * then refuse. Returns the raw lines (JSON.parse't, not otherwise read),
   * or null when there is nothing there or what is there does not parse as
   * this function wrote it.
   */
  function readNetworkStash(doc, service) {
    var svc = serviceMapOf(doc, service);
    var xu = svc && svc.value.pairs['x-unraid'];
    var raw = xu && xu.value && xu.value.kind === 'map' ? xu.value.pairs['network_stash'] : null;
    if (!raw || !raw.value || raw.value.kind !== 'scalar') return null;
    try {
      var parsed = JSON.parse(raw.value.value);
      // { after: '<key it followed>', lines: [...] }. `after` may legitimately
      // be '' (it was the first key), so only its type is checked. Anything
      // else at all — including the bare array an earlier build of this wrote
      // — is treated as not ours and dropped, because this block is as
      // hand-editable as the rest of the file.
      if (parsed && typeof parsed === 'object' && !Array.isArray(parsed) &&
          typeof parsed.after === 'string' &&
          Array.isArray(parsed.lines) && parsed.lines.length &&
          parsed.lines.every(function (l) { return typeof l === 'string'; }) &&
          stashLinesOk(parsed.lines, 'networks', svc.value.indent)) {
        return parsed;
      }
    } catch (e) { /* not our JSON */ }
    return null;
  }

  /**
   * setNetworkMode's way back: drops network_mode and puts back whatever
   * networks: block was set aside, verbatim, exactly as it was captured.
   * "Restoring validates what it finds" (PLAN_64 section 6) — a stash that
   * is not a JSON array of strings, hand-edited into nonsense or simply
   * gone, is dropped rather than guessed at, and the caller is told nothing
   * was restored rather than have this write something that looks plausible
   * but is not what was actually there.
   *
   * The stash is dropped whether or not it turns out restorable — a hand
   * edit since it was taken is not a reason to leave a second, unreadable
   * copy sitting in the file — but only after network_mode itself is
   * confirmed removable, so a refusal there never leaves the stash gone
   * with nothing put back for it.
   *
   * -> { ok: true, restored: true|false }
   * -> { ok: false, error: '<what to do next>' }
   */
  function restoreNetworkStash(doc, form, service) {
    var svc = serviceMapOf(doc, service);
    if (!svc) return { ok: false, error: 'That service could not be found — reopen the stack and try again.' };

    var lines = readNetworkStash(doc, service);
    var hadStash = !!svc.value.pairs['x-unraid'] &&
                   svc.value.pairs['x-unraid'].value.kind === 'map' &&
                   !!svc.value.pairs['x-unraid'].value.pairs['network_stash'];

    if (!removeKey(doc, form, service, ['network_mode'])) {
      return { ok: false, error: 'network_mode is written in a way the form cannot remove — remove it in the Compose view instead.' };
    }

    if (hadStash && !removeKey(doc, form, service, ['x-unraid', 'network_stash'])) {
      return { ok: false, error: 'The x-unraid block in this file is written in a way the form cannot change — edit it in the Compose view instead.' };
    }

    // hadStash but !lines means there was something there and it failed
    // stashLinesOk — say so, rather than let a discarded stash look
    // identical to a file that never had one.
    if (!lines) return hadStash ? { ok: true, restored: false, discarded: true }
                                 : { ok: true, restored: false };

    // Back where it was, using the key the stash recorded it followed — so a
    // set-aside and a restore leave the file in the order it was written in.
    // Two honest fallbacks: '' means it was the service's first key, and a
    // named key that has since been deleted by hand lands it just ahead of
    // the x-unraid tail, where every other freshly written service key goes.
    svc = serviceMapOf(doc, service);
    var at = null;
    if (lines.after !== '' && svc.value.pairs[lines.after]) {
      at = svc.value.pairs[lines.after].end;
    } else if (lines.after === '') {
      at = svc.value.start + 1;
    } else {
      var last = null;
      for (var i = 0; i < svc.value.keys.length; i++) {
        if (svc.value.keys[i] === 'x-unraid') continue;
        last = svc.value.pairs[svc.value.keys[i]];
      }
      at = last ? last.end : svc.value.start + 1;
    }
    splice(doc, at, 0, lines.lines);
    return { ok: true, restored: true };
  }

  /**
   * Adds a new service under `services:`, after the last existing one, seeded
   * with `image:` (blank) and `restart: unless-stopped` — two lines, never
   * one, the same rule addItem() follows when it creates a list key's first
   * entry alongside it: a bare "my-app:" with nothing under it is null, and
   * compose rejects the file.
   *
   * Unlike addDeclared, there is no "no block yet" case: a stack is a compose
   * file with at least one service already (see the stack model in
   * CLAUDE.md), so there is no conventional place to invent `services:` from
   * nothing, and this refuses instead of guessing one.
   *
   * Refuses (returns -1, writing nothing) for a name already taken, an
   * invalid name, a sealed `services:` map, or no `services:` key at all.
   *
   * Returns the inserted line, or -1.
   */
  function addService(doc, form, name) {
    if (!name || !SERVICE_NAME_RE.test(name)) return -1;
    if (!doc.root || doc.root.kind !== 'map') return -1;
    // Bypasses insertChild (it places the new service itself, not a child of
    // one), so the unread-tail refusal has to be repeated here — a name that
    // may already exist inside the unread region is every name once a region
    // is unread, which is exactly what closes the duplicate-service route.
    if (hasUnreadTail(doc)) return -1;

    var svc = servicesMapOf(doc);
    if (!svc) return -1;
    if (svc.pairs[name]) return -1;

    // Positioned after the last existing service, the same placement addItem
    // uses for a list's first entry.
    var indent = svc.indent;
    var after = null, i;
    for (i = 0; i < svc.keys.length; i++) {
      after = svc.pairs[svc.keys[i]];
    }

    var to = after ? after.end : svc.start + 1;
    var lines = [];

    // Match the file's own habit: if the service above this one is separated
    // from its neighbour by a blank line, the new one gets one too.
    if (after && after.leadStart > 0 && doc.lines[after.leadStart - 1] !== undefined &&
        doc.lines[after.leadStart - 1].trim() === '') {
      lines.push('');
    }

    // Nest the new service's settings the way the file already nests its
    // own, rather than assuming two spaces. A file written four deep would
    // otherwise get one service indented unlike every other, which is a
    // hand-authored habit broken for no reason.
    var childIndent = (after && after.value && after.value.kind === 'map')
                        ? after.value.indent : indent + 2;

    lines.push(pad(indent) + name + ':');
    lines.push(pad(childIndent) + 'image:');
    lines.push(pad(childIndent) + 'restart: unless-stopped');

    splice(doc, to, 0, lines);
    return to + lines.length - 1;
  }

  /**
   * Removes one declared name, and the whole <kind>: block with it when it
   * was the last one — a bare "networks:" is null and compose rejects it,
   * the same rule removeItem follows for a service's list key.
   *
   * Does not refuse when a service still references the name: PLAN_4.md's
   * dangling-reference advice already covers that, and compose reports it
   * too, so refusing here would block a legitimate two-step edit.
   */
  function removeDeclared(doc, kind, name) {
    if (!doc.root || doc.root.kind !== 'map') return false;
    var block = doc.root.pairs[kind];
    if (!block || !block.value || block.value.kind !== 'map') return false;
    var pair = block.value.pairs[name];
    if (!pair) return false;

    if (block.value.keys.length === 1) {
      spliceBlock(doc, block.leadStart, block.end);
      return true;
    }

    // leadStart takes the name's description comment, if any, along with it.
    splice(doc, pair.leadStart, pair.end - pair.leadStart, []);
    return true;
  }

  /**
   * Walks `path` from `getPair()` without creating anything, returning
   * {chain, leaf} — chain[0] is getPair()'s own pair, chain[i] the pair
   * holding path[0..i-1], leaf the pair at path's end — or null when
   * anything along the way is missing, sealed, opaque, or not a map.
   * Shared by removeKey (service-relative) and the x-unraid section stash
   * (root-relative, via a real x-unraid pair rather than a service one).
   */
  function walkToLeaf(getPair, path) {
    var pair = getPair();
    if (!pair) return null;

    var chain = [pair], i;
    for (i = 0; i < path.length - 1; i++) {
      if (!pair.value || pair.value.kind !== 'map') return null;
      pair = pair.value.pairs[path[i]];
      if (!pair) return null;
      chain.push(pair);
    }
    if (!pair.value || pair.value.kind !== 'map') return null;

    var leaf = pair.value.pairs[path[path.length - 1]];
    return leaf ? { chain: chain, leaf: leaf } : null;
  }

  // The outermost ancestor in `chain` that removing `leaf` would leave with
  // nothing else under it — walking upward while each level's only
  // remaining child is the one below it. `floor` is the lowest chain index
  // allowed to collapse: removeKey must never remove the service itself
  // (floor 1, chain[0]), while the section stash has nothing above x-unraid
  // that needs protecting (floor 0).
  function outermostEmptied(chain, leaf, floor) {
    var outermost = leaf;
    for (var i = chain.length - 1; i >= floor; i--) {
      if (chain[i].value.keys.length !== 1) break;
      outermost = chain[i];
    }
    return outermost;
  }

  /**
   * Removes the pair at `path` under a service, and any parent the removal
   * leaves with nothing else under it — a bare "healthcheck:" (or a mid-path
   * "deploy: resources:") is null, and compose refuses the file, the same
   * rule removeItem/removeDeclared already follow for a list key or a
   * declared name. Shared by setPart's blank-an-existing-leaf case and (Phase
   * 3) the tick-box's whole-block removal, so both walk the file the same way.
   *
   * Returns false when there is nothing at `path`, or a level along the way
   * is sealed, opaque, or not a map.
   */
  function removeKey(doc, form, service, path) {
    var found = walkToLeaf(function () { return serviceMapOf(doc, service); }, path);
    if (!found) return false;

    var outermost = outermostEmptied(found.chain, found.leaf, 1);
    spliceBlock(doc, outermost.leadStart, outermost.end);
    return true;
  }

  /**
   * removeKey's own logic, but for a path that starts inside x-unraid (the
   * two update-policy fields — PLAN_150 phase 4a) — never lets removal
   * collapse the x-unraid: block itself away, only whatever sits under it
   * ('update:', or the leaf alone). Floor 1 in removeKey protects the
   * service pair from a leaf's own removal collapsing the service itself;
   * here the same protection has to reach one level further, because
   * outermostEmptied only counts REAL keys — a scaffolded placeholder for a
   * sibling field (icon, project, notify…) is a comment, not a key, so it is
   * invisible to that count. Clearing "mode" back to Default when it was the
   * x-unraid map's only real key would otherwise take the whole block down
   * with it, comments and all — measured while proving this file's own
   * probe, not merely reasoned about. removeKey itself is left exactly as it
   * was: nothing else calls it with a path rooted at x-unraid, so nothing
   * else needs this.
   *
   * Returns false when there is nothing at `path`, or a level along the way
   * is sealed, opaque, or not a map.
   */
  function removeUpdateKey(doc, service, path) {
    var found = walkToLeaf(function () { return serviceMapOf(doc, service); }, path);
    if (!found) return false;

    var outermost = outermostEmptied(found.chain, found.leaf, 2);
    spliceBlock(doc, outermost.leadStart, outermost.end);

    // The floor above stops the collapse at x-unraid because a comment there
    // is invisible to the key count — but it must not leave a bare
    // "x-unraid:" husk behind either, which is what a stack this control
    // created the block for gets when its one real key goes away again. So
    // the block itself goes too, but only once nothing whatsoever is left
    // under it: no key, and no comment line. Read off the physical extent
    // rather than the key count, which is exactly the blindness the floor
    // exists to work around.
    var svc = serviceMapOf(doc, service);
    var xu = svc && svc.value && svc.value.kind === 'map' ? svc.value.pairs['x-unraid'] : null;
    if (xu && (!xu.value || (xu.value.kind === 'map' && xu.value.keys.length === 0))) {
      // The PHYSICAL extent, walked the way removePlaceholder() walks it —
      // from the line after the key to the last line still indented deeper
      // than it. pair.end stops at the last real key, so on a block holding
      // nothing but comments it stops before them, which is precisely the
      // case this must not mistake for empty.
      var bare = true, last = xu.start;
      for (var i = xu.start + 1; i < doc.lines.length; i++) {
        var line = doc.lines[i];
        if (/^[ 	]*$/.test(line)) continue;
        if (line.match(/^[ 	]*/)[0].length <= xu.indent) break;
        bare = false;
        last = i;
      }
      if (bare) spliceBlock(doc, xu.leadStart, Math.max(xu.end, last + 1));
    }
    return true;
  }

  /* =====================================================================
   * x-unraid.webhooks (PLAN_261) — a list of {event, url, enabled} at stack
   * level (service '') or under one service. The one list under x-unraid the
   * form edits, so it has its own small writers instead of the scalar-leaf
   * path: each one touches only the line(s) of the item named, by index, and
   * every other line — comments, other keys, order — is left as it was.
   * `enabled` is written only when false; true is the absence of the key.
   * ===================================================================== */

  // The map holding one scope's keys: the document root, or one service's map.
  function webhookScopeMap(doc, service) {
    if (service === '') return doc.root && doc.root.kind === 'map' ? doc.root : null;
    var p = serviceMapOf(doc, service);
    return p ? p.value : null;
  }

  // The live pieces of one scope's webhooks list, read fresh (every edit
  // re-parses, so nothing from before it may be held). Any piece is null when
  // it is absent or in a shape this cannot safely write into.
  function webhookParts(doc, service) {
    var map = webhookScopeMap(doc, service);
    var xu = map ? map.pairs['x-unraid'] || null : null;
    var xmap = xu && xu.value && xu.value.kind === 'map' ? xu.value : null;
    var wp = xmap ? xmap.pairs['webhooks'] || null : null;
    var seq = wp && wp.value && wp.value.kind === 'seq' ? wp.value : null;
    return { map: map, xu: xu, xmap: xmap, wp: wp, seq: seq };
  }

  /**
   * The webhooks one scope declares, in file order:
   * { items: [{event, url, enabled, unreadable}], unreadable }.
   * An item the form cannot edit (not a map, or an event/url that is not a
   * plain scalar) comes back with unreadable: true and is never written to;
   * the whole list is unreadable when its key holds something other than a
   * block list (a flow list, an alias), so nothing is added into it.
   */
  function readWebhooks(doc, service) {
    var out = { items: [], unreadable: false };
    var p = webhookParts(doc, service);
    if (p.xu && p.xu.value && !p.xmap) { out.unreadable = true; return out; }   // x-unraid: {…} or a scalar
    if (!p.wp) return out;
    if (p.wp.value && !p.seq) { out.unreadable = true; return out; }
    if (!p.seq) return out;                                                    // a bare "webhooks:"
    p.seq.items.forEach(function (it) {
      var m = it.value && it.value.kind === 'map' ? it.value : null;
      var ev = m ? scalarWordOf(m.pairs['event']) : null;
      var url = m ? scalarWordOf(m.pairs['url']) : null;
      var en = m && m.pairs['enabled'] ? scalarWordOf(m.pairs['enabled']) : null;
      out.items.push({
        event: ev === null ? '' : ev,
        url: url === null ? '' : url,
        enabled: !(en !== null && /^false$/i.test(en)),
        unreadable: !m || ev === null || url === null ||
                    (!!m.pairs['enabled'] && en === null)
      });
    });
    return out;
  }

  function webhookItemAt(doc, service, index) {
    var p = webhookParts(doc, service);
    var item = p.seq ? p.seq.items[index] : null;
    if (!item) return null;
    p.item = item;
    p.imap = item.value && item.value.kind === 'map' ? item.value : null;
    return p;
  }

  // Adds one webhook at the end of the scope's list, creating the list (and
  // the scope's x-unraid block when it has none) as needed. item is
  // {event, url, enabled}. Returns true, or false with the file untouched.
  function addWebhook(doc, service, item) {
    if (hasUnreadTail(doc)) return false;
    var evRaw  = emitScalar(item.event, 'plain', false);
    var urlRaw = emitScalar(item.url,   'plain', false);
    if (evRaw === null || urlRaw === null) return false;
    var before = doc.lines.slice();
    var countBefore = readWebhooks(doc, service).items.length;
    function rollback() { doc.lines = before; splice(doc, 0, 0, []); return false; }

    var p = webhookParts(doc, service);
    if (!p.map) return false;
    if (!p.xu) {
      if (service === '') {
        // A stack-level block has to land ahead of services:, as the scaffold
        // writer places it, not at the end of the file behind everything it
        // describes.
        var sv = doc.root.pairs['services'];
        if (!sv) return false;
        splice(doc, sv.leadStart, 0, [pad(doc.root.indent) + 'x-unraid:']);
      } else if (insertChild(doc, serviceMapOf(doc, service), 'x-unraid', null) < 0) {
        return rollback();
      }
      p = webhookParts(doc, service);
    }
    if (!p.xu || (p.xu.value && !p.xmap)) return rollback();   // a shape this cannot write into

    function itemLines(dash, cont) {
      var l = [dash + 'event: ' + evRaw, cont + 'url: ' + urlRaw];
      if (item.enabled === false) l.push(cont + 'enabled: false');
      return l;
    }
    var at, lines;
    if (p.seq) {
      var last = p.seq.items[p.seq.items.length - 1];
      lines = itemLines(pad(p.seq.indent) + '-' + pad(Math.max(1, last.contentCol - last.indent - 1)),
                        pad(last.contentCol));
      at = p.seq.end;
    } else if (p.wp && !p.wp.value) {                // a bare "webhooks:" with nothing under it
      lines = itemLines(pad(p.wp.indent + 2) + '- ', pad(p.wp.indent + 4));
      at = p.wp.end;
    } else if (p.wp) {
      return rollback();                              // a flow list, alias or scalar
    } else {
      var ind = p.xmap ? p.xmap.indent : p.xu.indent + 2;
      var lastKey = p.xmap && p.xmap.keys.length ? p.xmap.pairs[p.xmap.keys[p.xmap.keys.length - 1]] : null;
      at = lastKey ? lastKey.end : (p.xmap ? p.xmap.start : p.xu.end);
      lines = [pad(ind) + 'webhooks:'].concat(itemLines(pad(ind + 2) + '- ', pad(ind + 4)));
    }
    splice(doc, at, 0, lines);

    // The write is trusted only once the file reads back with one more item.
    return readWebhooks(doc, service).items.length === countBefore + 1 ? true : rollback();
  }

  // Changes event, url and/or enabled of the item at `index`. Only the
  // keys present in `patch` are touched. Returns true, or false with the file
  // untouched (an item the form cannot read is never written over).
  function setWebhook(doc, service, index, patch) {
    if (hasUnreadTail(doc)) return false;
    var before = doc.lines.slice();
    function rollback() { doc.lines = before; splice(doc, 0, 0, []); return false; }

    var keys = ['event', 'url', 'enabled'];
    for (var i = 0; i < keys.length; i++) {
      var key = keys[i];
      if (patch[key] === undefined) continue;
      var h = webhookItemAt(doc, service, index);          // re-read: the last write re-parsed
      if (!h || !h.imap) return rollback();
      var pair = h.imap.pairs[key];

      if (key === 'enabled' && patch.enabled !== false) {
        // Back to the default: the key goes, comment lines above it with it.
        if (!pair) continue;
        if (pair.start === h.item.start) {
          // "- enabled: false" shares its line with the dash, so it cannot go
          // alone; it is written true instead.
          if (!pair.value || pair.value.kind !== 'scalar' ||
              !writeScalar(doc, scalarSpot(pair.value), 'true', 'bare')) return rollback();
        } else {
          spliceBlock(doc, pair.leadStart, pair.end);
        }
        continue;
      }

      var text = key === 'enabled' ? 'false' : String(patch[key]);
      var style = key === 'enabled' ? 'bare' : 'plain';
      if (pair) {
        if (!pair.value || pair.value.kind !== 'scalar') return rollback();
        if (pair.value.value === text) continue;
        if (!writeScalar(doc, scalarSpot(pair.value), text, key === 'enabled' ? 'bare' : pair.value.style)) return rollback();
      } else {
        var raw = emitScalar(text, style, false);
        if (raw === null) return rollback();
        splice(doc, h.imap.end, 0, [pad(h.imap.indent) + key + ': ' + raw]);
      }
    }
    return true;
  }

  // Removes the item at `index`. The last one takes the webhooks: key with it
  // (a bare key is null and compose-valid but pointless), and an x-unraid
  // block this wrote and nothing else uses goes too.
  function removeWebhook(doc, service, index) {
    if (hasUnreadTail(doc)) return false;
    var h = webhookItemAt(doc, service, index);
    if (!h) return false;
    if (h.seq.items.length > 1) { spliceBlock(doc, h.item.leadStart, h.item.end); return true; }

    spliceBlock(doc, h.wp.leadStart, h.wp.end);
    var p = webhookParts(doc, service);
    if (p.xu && (!p.xu.value || (p.xmap && p.xmap.keys.length === 0))) {
      // Physical extent, as removeUpdateKey() measures it: a block still
      // holding comment lines is not a husk, and those are the author's.
      var bare = true, last = p.xu.start;
      for (var i = p.xu.start + 1; i < doc.lines.length; i++) {
        var line = doc.lines[i];
        if (/^[ \t]*$/.test(line)) continue;
        if (line.match(/^[ \t]*/)[0].length <= p.xu.indent) break;
        bare = false;
        last = i;
      }
      if (bare) spliceBlock(doc, p.xu.leadStart, Math.max(p.xu.end, last + 1));
    }
    return true;
  }

  /**
   * removeKey's twin for a top-level declaration rather than a service —
   * setPart()'s declaration branch uses this to drop whichever of
   * driver/external is losing when the row's one box swaps between them.
   * Rooted at declPairOf() instead of serviceMapOf(); floor 1 is what stops
   * the declaration's own name line being removed along with its last
   * remaining key, the same protection floor 1 gives the service pair in
   * removeKey above — chain[0] here is the declaration pair itself.
   *
   * Returns false when there is nothing at `path`, or a level along the way
   * is sealed, opaque, or not a map.
   */
  function removeDeclKey(doc, kind, name, path) {
    var found = walkToLeaf(function () { return declPairOf(doc, kind, name); }, path);
    if (!found) return false;

    var outermost = outermostEmptied(found.chain, found.leaf, 1);
    spliceBlock(doc, outermost.leadStart, outermost.end);
    return true;
  }

  /**
   * Reads x-unraid.sections into {service: {key: false | {after, lines}}} —
   * the map a section's tick state, and a stashed block, both live in. A
   * malformed entry — not the boolean false, and not JSON for an object
   * with a null-or-string `after` and an array-of-strings `lines` — is
   * skipped rather than thrown on: this runs on every render of every file,
   * including one somebody has hand-edited.
   */
  function readSections(doc) {
    var out = {};
    if (!doc.root || doc.root.kind !== 'map') return out;
    var xu = doc.root.pairs['x-unraid'];
    var block = xu && xu.value && xu.value.kind === 'map' ? xu.value.pairs['sections'] : null;
    if (!block || !block.value || block.value.kind !== 'map') return out;

    for (var s = 0; s < block.value.keys.length; s++) {
      var svcName = block.value.keys[s];
      var svcMap = block.value.pairs[svcName].value;
      if (!svcMap || svcMap.kind !== 'map') continue;

      var entry = {};
      for (var k = 0; k < svcMap.keys.length; k++) {
        var key = svcMap.keys[k];
        var v = svcMap.pairs[key].value;
        if (!v || v.kind !== 'scalar') continue;

        if (v.style === 'plain' && v.value === 'false') { entry[key] = false; continue; }
        try {
          var parsed = JSON.parse(v.value);
          if (parsed && typeof parsed === 'object' &&
              (parsed.after === null || typeof parsed.after === 'string') &&
              Array.isArray(parsed.lines) &&
              parsed.lines.every(function (l) { return typeof l === 'string'; })) {
            // gap and blank say where the block sat relative to the key above
            // it; both are optional, and both default to "flush against it",
            // which is what an entry written before they existed meant. A
            // hand-edited nonsense value falls back the same way rather than
            // moving the block somewhere arbitrary.
            var gap = typeof parsed.gap === 'number' && parsed.gap >= 0 ? Math.floor(parsed.gap) : 0;
            entry[key] = { after: parsed.after, lines: parsed.lines,
                           gap: gap, blank: parsed.blank === true };
          }
        } catch (e) { /* not our JSON — ignore rather than throw */ }
      }
      if (Object.keys(entry).length) out[svcName] = entry;
    }
    return out;
  }

  /**
   * Whether a readSections() entry means the section is switched off: the
   * bare `false`, or a stash object actually holding lines. There is no
   * stored shape that means "shown" — a shown section has no entry at all,
   * because the compose block itself is the record. This lives beside
   * readSections() rather than in stacks.js because the meaning of the
   * stored shape belongs with the code that writes it; a caller testing the
   * shape by hand is what let a truthy stash be mistaken for "on", making a
   * tick box's restore path unreachable. An object with an empty `lines`
   * deliberately reads as not hidden, so a malformed or hand-edited entry
   * cannot hide a section permanently — the same forgiving direction
   * readSections() already takes with its "skip rather than throw" comment.
   */
  function sectionHidden(entry) {
    if (entry === false) return true;
    return !!(entry && entry.lines && entry.lines.length);
  }

  // The one place that writes or clears one x-unraid.sections.<service>
  // entry, used by setSectionState (a true/false/null tick state) and
  // stashSection (the captured-lines object) alike. `value` is JSON.stringify'd
  // unless it is the literal boolean false, which is written bare so it reads
  // as a deliberate "hidden" flag rather than another JSON string. An
  // existing entry is overwritten in place rather than appended again, which
  // would leave two lines for the same key and a "first one wins" warning.
  function writeSectionEntry(doc, service, key, value) {
    // ensurePath now rolls back its own partial work, but this function still
    // writes the leaf itself afterwards (writeScalar or insertChild below),
    // which is work ensurePath does not cover — a failure there must undo the
    // levels ensurePath *did* manage to create, so this snapshot stays.
    // splice re-parses from the restored array, which is all that reverting
    // takes.
    var before = doc.lines.slice();
    function refuse() {
      doc.lines = before;
      splice(doc, 0, 0, []);
      return false;
    }

    var pair = ensurePath(doc, function () {
      return doc.root && doc.root.kind === 'map'
             ? { indent: -2, value: doc.root, end: doc.root.end } : null;
    }, ['x-unraid', 'sections', service], 'x-unraid');
    if (!pair || (pair.value && pair.value.kind !== 'map')) return refuse();

    var map = pair.value && pair.value.kind === 'map' ? pair.value : null;
    var existing = map ? map.pairs[key] : null;
    var raw = value === false ? false : JSON.stringify(value);

    if (existing && existing.value && existing.value.kind === 'scalar') {
      var done = raw === false ? writeScalar(doc, scalarSpot(existing.value), 'false', 'bare')
                               : writeScalar(doc, scalarSpot(existing.value), raw, 'plain');
      return done || refuse();
    }
    return insertChild(doc, pair, key, raw, null, value === false) >= 0 || refuse();
  }

  // Removes one x-unraid.sections.<service>.<key> entry, and any level of
  // the map it leaves empty — sections, and x-unraid itself, are exactly as
  // unwelcome empty as any other block this file writes. Missing already is
  // not a failure: setSectionState's null state means "no opinion", and
  // that is already true when there is nothing recorded.
  function removeSectionEntry(doc, service, key) {
    var found = walkToLeaf(function () {
      return doc.root && doc.root.kind === 'map' ? doc.root.pairs['x-unraid'] : null;
    }, ['sections', service, key]);
    if (!found) return true;

    var outermost = outermostEmptied(found.chain, found.leaf, 0);
    spliceBlock(doc, outermost.leadStart, outermost.end);
    return true;
  }

  /**
   * The single place that touches an x-unraid.sections entry's on/off state.
   * `state` is true (ticked on, nothing stashed yet — {"after":null,"lines":[]}),
   * false (ticked off deliberately, nothing to restore), or null (no
   * opinion — the entry is removed outright). stashSection and
   * restoreSection use this rather than writing the map themselves.
   */
  function setSectionState(doc, form, service, key, state) {
    if (state === null) return removeSectionEntry(doc, service, key);
    return writeSectionEntry(doc, service, key, state === true ? { after: null, lines: [] } : false);
  }

  // Where a restored line goes: right after `afterKey`'s own span, as the
  // map's first child when afterKey is null, or at the end of the map when
  // afterKey named a key that is no longer there — a hand-edit since the
  // stash was taken is not a reason to fail. Shared by restoreSection's two
  // cases (the immediate parent survived; it did not, and is rebuilt).
  function spliceTarget(map, ownerPair, afterKey) {
    if (afterKey === null) return map ? map.start : ownerPair.end;
    var afterPair = map ? map.pairs[afterKey] : null;
    if (afterPair) return afterPair.end;
    return map && map.keys.length ? map.pairs[map.keys[map.keys.length - 1]].end
                                   : (map ? map.start : ownerPair.end);
  }

  /**
   * Moves a service's section — `path` is its compose path, e.g.
   * ['healthcheck'], ['deploy','resources'] or ['ports'] — out of the file
   * proper and into x-unraid.sections.<service>.<path.join('.')> as one
   * JSON line, verbatim: the lines are carried across as they stand, never
   * read into values and rebuilt. The write happens before the removal, and
   * is undone if the removal then fails, so a refusal never destroys a block
   * without recording where it went.
   *
   * `after` records the position of whichever ancestor removeKey (below)
   * will actually delete — the leaf itself when its own parent survives
   * (has other children), or the parent when it does not, and so on upward.
   * That is the same ancestor outermostEmptied finds, so restoreSection can
   * always place what it rebuilds using the one stored name, whether that
   * turns out to be the leaf's own old neighbour or the service's.
   *
   * Returns false when the block cannot be found, or is written in a way
   * this parser cannot safely lift out (sealed, opaque, not a map/scalar).
   */
  function stashSection(doc, form, service, path) {
    var found = walkToLeaf(function () { return serviceMapOf(doc, service); }, path);
    if (!found) return false;

    var outermost = outermostEmptied(found.chain, found.leaf, 1);
    var fullChain = found.chain.concat([found.leaf]);
    var idx = fullChain.indexOf(outermost);           // >= 1: index 0 (the service) is protected
    var parentMap = fullChain[idx - 1].value;
    var pos = parentMap.keys.indexOf(path[idx - 1]);
    var after = pos > 0 ? parentMap.keys[pos - 1] : null;

    // Where the removed block sat, measured from the end of the key above it
    // rather than from an absolute line number, which the removal itself
    // invalidates. Without this a block separated from its neighbour by a
    // blank line comes back on the wrong side of that blank.
    var anchorEnd = after ? parentMap.pairs[after].end : parentMap.start;
    var gap = outermost.leadStart - anchorEnd;

    // spliceBlock (see removeKey) drops the blank line ABOVE a block when
    // there is one below it too, so that removing a block from between two
    // others does not leave a double blank behind. Mirror that test here:
    // the blank is part of what is about to be removed, so it is part of what
    // has to come back, and restoreSection puts it back by prepending one.
    var blank = outermost.leadStart > 0 &&
                (doc.lines[outermost.leadStart - 1] || '').trim() === '' &&
                (doc.lines[outermost.end] || '').trim() === '';

    // Strip the leaf's own base indent — measured off its first line that
    // actually has one, since a blank line would report an indent of nothing
    // and leave the whole block un-stripped — so the relative indent inside
    // the block survives and only the absolute level is lost. restoreSection
    // adds back whatever the target needs when the block returns.
    var leaf = found.leaf;
    var raw = doc.lines.slice(leaf.leadStart, leaf.end);
    var base = 0;
    for (var bi = 0; bi < raw.length; bi++) {
      if (raw[bi].trim() === '') continue;
      base = raw[bi].length - raw[bi].replace(/^ */, '').length;
      break;
    }
    var lines = raw.map(function (l) { return l.trim() === '' ? '' : l.slice(base); });

    // An entry with nothing after its dash is an unfinished edit rather than
    // something anyone wrote — compose refuses one outright — so it is not
    // carried across. Dropping them can leave the key standing on its own,
    // which is nothing worth keeping at all: that records as plainly off, and
    // is right in both directions — an accurate marker for a section that is
    // off by default, and exactly what "switched off" means for one that is on
    // by default. A block that had no blanks in it is stored as it stands, so
    // a hand-written key with nothing under it still comes back.
    var kept = lines.filter(function (l) { return !/^ *- *$/.test(l); });
    var nothingLeft = kept.length !== lines.length && kept.length < 2;

    var key = path.join('.');
    if (!writeSectionEntry(doc, service, key,
                           nothingLeft ? false
                                       : { after: after, gap: gap, blank: blank, lines: kept })) return false;

    if (!removeKey(doc, form, service, path)) {
      // Should never happen — the same path was just walked successfully
      // above — but undo the write rather than leave a stash entry behind
      // for a block that is still live in the file.
      setSectionState(doc, form, service, key, null);
      return false;
    }
    return true;
  }

  /**
   * Splices a stashed block's lines back into a service. Whether the leaf's
   * immediate parent still exists decides how: if it does, `after` was
   * recorded relative to it (stashSection found nothing to collapse) and
   * the leaf's own lines splice straight in; if it does not — removeKey
   * took it along with the leaf, its only child — `after` was recorded
   * relative to the service instead, and the whole missing chain (each
   * absent level, then the leaf) is rebuilt as one unit and spliced in
   * together, since every level between the service and the leaf was, by
   * construction, an only child too.
   *
   * Returns true whether or not there was anything to splice — a `false`
   * entry, a missing one, or one holding no lines all mean "nothing to
   * restore", not a failure. Returns false only when the service itself
   * cannot be read, or a surviving parent turns out sealed or not a map.
   */
  function restoreSection(doc, form, service, key) {
    // The two splice() calls below place the restored lines directly, rather
    // than through insertChild, so the unread-tail refusal has to be
    // repeated here too.
    if (hasUnreadTail(doc)) return false;

    var sections = readSections(doc);
    var entry = sections[service] ? sections[service][key] : undefined;
    if (!entry || !entry.lines || !entry.lines.length) {
      return setSectionState(doc, form, service, key, null);
    }

    // The entry's first stored line is whichever key stashSection found
    // outermost when it emptied the block, not necessarily the last
    // segment of `key` itself, so no particular name can be expected here
    // — null accepts any single mapping key. A stash that fails this is
    // dropped exactly like an empty one, rather than left as a second,
    // unreadable copy sitting in the file.
    if (!stashLinesOk(entry.lines, null)) {
      return setSectionState(doc, form, service, key, null);
    }

    var path = key.split('.');
    var svc = serviceMapOf(doc, service);
    if (!svc) return false;

    var parent = svc, exists = true, i;
    for (i = 0; i < path.length - 1 && exists; i++) {
      var m = parent.value && parent.value.kind === 'map' ? parent.value : null;
      if (parent.value && !m) return false;
      var next = m ? m.pairs[path[i]] : null;
      if (!next) { exists = false; break; }
      parent = next;
    }

    // Back to the exact line the removal took it from: the key above it, plus
    // however far past that key's end it sat, less the blank line spliceBlock
    // collapsed on the way out (prepended below, so the block and its blank
    // go back as the one span they were removed as). An entry written before
    // this was recorded reads as no gap and no blank, which is what the
    // common case — a block flush against its neighbour — means anyway.
    var gap = entry.gap || 0;
    var lead = entry.blank ? [''] : [];

    var lines;
    if (exists) {
      var map = parent.value && parent.value.kind === 'map' ? parent.value : null;
      if (parent.value && !map) return false;
      var indent = map ? map.indent : parent.indent + 2;
      lines = lead.concat(entry.lines.map(function (l) { return l === '' ? '' : pad(indent) + l; }));
      splice(doc, spliceTarget(map, parent, entry.after) + gap - lead.length, 0, lines);
    } else {
      // The file's own nesting step, not two spaces: a file indented by four
      // rebuilds "deploy:" then "resources:" four apart, or the restored block
      // sits at an indent the rest of the file never uses. The stashed lines
      // already carry their own relative indent, so only the levels rebuilt
      // here need this.
      var step = svc.value.indent - svc.indent;
      if (step < 1) step = 2;
      var svcIndent = svc.value.indent;
      var built = [];
      for (i = 0; i < path.length - 1; i++) {
        built.push(pad(svcIndent) + path[i] + ':');
        svcIndent += step;
      }
      var finalIndent = svcIndent;
      entry.lines.forEach(function (l) { built.push(l === '' ? '' : pad(finalIndent) + l); });
      built = lead.concat(built);
      splice(doc, spliceTarget(svc.value, svc, entry.after) + gap - lead.length, 0, built);
    }

    return setSectionState(doc, form, service, key, null);
  }

  /**
   * Whether restoreSection would actually restore what is stashed for one
   * service/key, without doing the restore or the discard — the UI needs to
   * warn before the entry is dropped, and restoreSection's own return value
   * is a plain boolean existing callers already depend on. Returns null when
   * there is nothing stashed (nothing to say), true or false otherwise.
   */
  function sectionStashOk(doc, service, key) {
    var sections = readSections(doc);
    var entry = sections[service] ? sections[service][key] : undefined;
    if (!entry || !entry.lines || !entry.lines.length) return null;
    return stashLinesOk(entry.lines, null);
  }

  /* =====================================================================
   * The ports note (PLAN_104)
   * =====================================================================
   *
   * A service on a macvlan/ipvlan network cannot carry a live `ports:` —
   * Docker's macvlan driver has no NAT to map a port through, and refuses the
   * file outright. What replaces it is a commented block sitting exactly
   * where `ports:` would be:
   *
   *     # ports:
   *     #   - "8080"        # the admin page
   *     #   - "8081"
   *
   * Comment lines are invisible to the parser above (classify() marks them
   * 'comment' and parseMap/parseSeq skip straight past), so this block is
   * found and written by direct line text rather than through the parse
   * tree. That is also what makes the round trip exact: every line in the
   * block is transformed at a fixed column with a fixed two-character
   * marker ('#' plus one space) inserted after the service's own key
   * indentation, and undone by stripping exactly that back off — so
   * whatever was on the line before (a trailing comment, odd internal
   * spacing, anything) survives untouched on either side of the trip.
   *
   * None of the four functions below decide *when* to act — no netKind
   * check, no automatic rewriting. They are just the read/write primitives
   * PLAN_104's UI moments call.
   */

  // Inserts the block's marker ('#' + one space) at `keyIndent`, keeping
  // everything from that column onward exactly as it was. The one-space
  // marker is what turns "ports:" into "# ports:" and "  - \"8080\"" (a
  // child line already indented past keyIndent) into "#   - \"8080\"" —
  // see the section comment above for why this is always invertible.
  function portsCommentLine(line, keyIndent) {
    var tail = line.length > keyIndent ? line.slice(keyIndent) : '';
    return pad(keyIndent) + '#' + (tail === '' ? '' : ' ' + tail);
  }

  // The exact reverse of portsCommentLine: strips the marker, and the one
  // separator space if the line actually has one (a hand-written comment
  // with no space, or several, after the '#' is read back faithfully rather
  // than normalised).
  function portsUncommentLine(line, keyIndent) {
    var tail = line.slice(keyIndent + 1);
    if (tail.charAt(0) === ' ') tail = tail.slice(1);
    return pad(keyIndent) + tail;
  }

  // Finds the commented block belonging to `service`, if any: a `# ports:`
  // line at the service's own key indentation, plus every following comment
  // line at that same indentation whose content (after the '#') is indented
  // further than the header's — which is what lets a hand-written comment
  // that happens to start "# ports:" be picked up as this note (PLAN_104
  // says that is fine: it IS that note, shown and written back as it
  // stands). Returns null when the service cannot be read or no such block
  // exists; otherwise {svc, keyIndent, start, end} — start/end are line
  // indices, end exclusive, the same convention as every other range here.
  function findPortsNote(doc, service) {
    var svc = serviceMapOf(doc, service);
    if (!svc) return null;
    var keyIndent = svc.value.indent;
    var marker = pad(keyIndent) + '#';

    // The service's own physical extent — every line indented deeper than
    // the service key, blank lines included — not svc.value.end, which can
    // stop short of a trailing comment the parser never attached to a key.
    var limit = svc.start + 1, i = svc.start + 1;
    while (i < doc.lines.length) {
      var ln = doc.lines[i];
      if (!/^\s*$/.test(ln)) {
        var lead = ln.match(/^[ \t]*/)[0].length;
        if (lead <= svc.indent) break;
        limit = i + 1;
      }
      i++;
    }

    var headerIdx = -1, headerContentIndent = 0;
    for (i = svc.value.start; i < limit; i++) {
      var line = doc.lines[i];
      if (line.slice(0, marker.length) !== marker) continue;
      var content = line.slice(marker.length);
      var stripped = content.replace(/^[ \t]*/, '');
      if (!/^ports\s*:/.test(stripped)) continue;
      headerIdx = i;
      headerContentIndent = content.length - stripped.length;
      break;
    }
    if (headerIdx < 0) return null;

    var end = headerIdx + 1;
    while (end < limit) {
      var l2 = doc.lines[end];
      if (l2.slice(0, marker.length) !== marker) break;
      var c2 = l2.slice(marker.length);
      var s2 = c2.replace(/^[ \t]*/, '');
      if (c2.length - s2.length <= headerContentIndent) break;
      end++;
    }

    return { svc: svc, keyIndent: keyIndent, start: headerIdx, end: end };
  }

  /**
   * portsNote(doc, service) -> { present, lines, range }
   *
   * Reads the commented ports block described above without changing
   * anything. `lines` are the block's inner lines (everything but the
   * `# ports:` header) with the comment marker and the block's own
   * indentation stripped, so a caller sees `- "8080"        # the admin
   * page` — the text as written, nothing normalised beyond that leading
   * indent. `range` is {start, end} in line indices (end exclusive) or null
   * when no block is present.
   */
  function portsNote(doc, service) {
    var found = findPortsNote(doc, service);
    if (!found) return { present: false, lines: [], range: null };

    var lines = [];
    for (var i = found.start + 1; i < found.end; i++) {
      var live = portsUncommentLine(doc.lines[i], found.keyIndent);
      lines.push(live.replace(/^\s+/, ''));
    }
    return { present: true, lines: lines, range: { start: found.start, end: found.end } };
  }

  /**
   * setPortsNote(doc, service, lines) -> bool
   *
   * Writes the note back from the same shape portsNote() reads: each entry
   * in `lines` becomes one commented child line under a `# ports:` header.
   * An empty array removes the block entirely. Updates in place — the block
   * keeps whatever position it already had — or, when none exists yet, adds
   * one at the end of the service's own keys. Never touches any other
   * comment in the service, because only the block's own line range (or a
   * single insertion point) is spliced.
   */
  function setPortsNote(doc, service, lines) {
    if (hasUnreadTail(doc)) return false;
    var svc = serviceMapOf(doc, service);
    if (!svc) return false;
    var found = findPortsNote(doc, service);
    var keyIndent = found ? found.keyIndent : svc.value.indent;

    if (!lines || !lines.length) {
      if (!found) return true;                // nothing to remove
      splice(doc, found.start, found.end - found.start, []);
      return true;
    }

    var built = [pad(keyIndent) + '# ports:'];
    lines.forEach(function (l) { built.push(pad(keyIndent) + '#   ' + l); });

    if (found) {
      splice(doc, found.start, found.end - found.start, built);
    } else {
      splice(doc, svc.value.end, 0, built);
    }
    return true;
  }

  // True when any sealed region of the given reason overlaps [start, end) —
  // used below to refuse commenting out a block this file cannot prove is
  // safe to touch: an anchor commented out here could be the only definition
  // an alias elsewhere in the file depends on, and a broken alias is a file
  // that will not load at all, which is worse than refusing.
  function sealedReasonIn(doc, start, end, reasons) {
    var sealed = doc.sealed || [];
    for (var i = 0; i < sealed.length; i++) {
      var s = sealed[i];
      if (reasons.indexOf(s.reason) < 0) continue;
      if (s.start < end && s.end > start) return true;
    }
    return false;
  }

  /**
   * commentOutPorts(doc, service) -> { ok, count, error }
   *
   * Turns a live `ports:` block into the commented form above, in place —
   * same lines, same position, every trailing comment still beside the
   * entry it was written next to. `count` is how many port entries were
   * commented. Refuses (ok:false) rather than write a broken file when the
   * block holds an anchor or alias: commenting out an anchor's definition
   * can break an alias elsewhere in the file that depends on it, and this
   * function has no way to know whether one does.
   */
  function commentOutPorts(doc, service) {
    if (hasUnreadTail(doc)) {
      return { ok: false, count: 0, error: 'This file has a line the form cannot read, so nothing can be changed until that is fixed by hand.' };
    }
    var svc = serviceMapOf(doc, service);
    if (!svc) return { ok: false, count: 0, error: 'That service could not be found.' };
    var portsPair = svc.value.pairs['ports'];
    if (!portsPair || !portsPair.value) {
      return { ok: false, count: 0, error: 'This service has no live ports setting to comment out.' };
    }
    if (portsPair.value.kind !== 'seq') {
      return { ok: false, count: 0, error: 'The ports setting is written in a form this cannot safely comment out.' };
    }
    if (sealedReasonIn(doc, portsPair.start, portsPair.end, ['anchor', 'alias'])) {
      return { ok: false, count: 0, error: 'This ports block holds an anchor or alias, and commenting it out could break something elsewhere in the file that depends on it, so it has been left alone.' };
    }

    var keyIndent = portsPair.indent;
    var count = portsPair.value.items.length;
    var newLines = [];
    for (var i = portsPair.start; i < portsPair.end; i++) {
      newLines.push(portsCommentLine(doc.lines[i], keyIndent));
    }
    splice(doc, portsPair.start, portsPair.end - portsPair.start, newLines);
    return { ok: true, count: count, error: '' };
  }

  /**
   * restorePorts(doc, service) -> { ok, count, error }
   *
   * The exact reverse of commentOutPorts(): the commented block found by
   * findPortsNote() becomes live YAML again, in place. Refuses when there is
   * no such block, or when the service already has a live `ports:` — writing
   * a second one would be a corrupted file, not a restore.
   */
  function restorePorts(doc, service) {
    if (hasUnreadTail(doc)) {
      return { ok: false, count: 0, error: 'This file has a line the form cannot read, so nothing can be changed until that is fixed by hand.' };
    }
    var svc = serviceMapOf(doc, service);
    if (!svc) return { ok: false, count: 0, error: 'That service could not be found.' };
    if (svc.value.pairs['ports']) {
      return { ok: false, count: 0, error: 'This service already has a live ports setting, so there is nothing to restore into.' };
    }
    var found = findPortsNote(doc, service);
    if (!found) {
      return { ok: false, count: 0, error: 'There is no commented-out ports note on this service to restore.' };
    }

    var newLines = [], count = 0;
    for (var i = found.start; i < found.end; i++) {
      var live = portsUncommentLine(doc.lines[i], found.keyIndent);
      newLines.push(live);
      if (i > found.start && /^\s*-/.test(live)) count++;
    }
    splice(doc, found.start, found.end - found.start, newLines);
    return { ok: true, count: count, error: '' };
  }

  /* =====================================================================
   * Renaming a service
   * =====================================================================
   *
   * A service's name is the key under `services:`, so the rename itself is
   * one writeScalar on that key. The rest of this is finding every other
   * place compose lets one service name another — depends_on, links,
   * volumes_from, network_mode and an in-file extends — and rewriting only
   * the part of each that is the name, leaving any alias, mode or condition
   * beside it untouched. Anything sealed (an anchor, alias or flow list) is
   * left alone, same as everywhere else in this file: guessing inside an
   * opaque region is how a working file gets corrupted.
   */

  var SERVICE_NAME_RE = /^[a-zA-Z0-9._-]+$/;
  // hostname: is deliberately NOT here — it is the container's own name for
  // itself, not a reference to another service, so a rename must leave it
  // alone (decided 2026-09-24, PLAN_169 F6: R2-12 first assumed the
  // opposite and was wrong). external_links: shares links:'s
  // "name:alias" shape and is added here for the same reason links: is.
  var LINK_LIKE_KEYS = ['links', 'volumes_from', 'external_links'];

  // Appends a {spot, decoded} edit for every reference to oldName found
  // among the five keys a rename must follow, inside one service's map.
  function collectServiceRefs(edits, svcMap, oldName, newName) {
    var dep = svcMap.pairs['depends_on'];
    if (dep && dep.value) {
      if (dep.value.kind === 'seq') {
        for (var i = 0; i < dep.value.items.length; i++) {
          var v = dep.value.items[i].value;
          if (v && v.kind === 'scalar' && v.value === oldName) {
            edits.push({ spot: scalarSpot(v), decoded: newName });
          }
        }
      } else if (dep.value.kind === 'map' && dep.value.pairs[oldName]) {
        // The map form means the service name is a KEY ("db:" with
        // "condition:" under it), not a value.
        edits.push({ spot: keySpot(dep.value.pairs[oldName]), decoded: newName });
      }
    }

    // links and volumes_from share a shape: a bare name, or "name:alias" /
    // "name:mode" — only the part before the colon is the service name.
    for (var lk = 0; lk < LINK_LIKE_KEYS.length; lk++) {
      var p = svcMap.pairs[LINK_LIKE_KEYS[lk]];
      if (!p || !p.value || p.value.kind !== 'seq') continue;
      for (var j = 0; j < p.value.items.length; j++) {
        var iv = p.value.items[j].value;
        if (!iv || iv.kind !== 'scalar') continue;
        var colon = iv.value.indexOf(':');
        var name = colon < 0 ? iv.value : iv.value.slice(0, colon);
        if (name === oldName) {
          edits.push({ spot: scalarSpot(iv), decoded: newName + (colon < 0 ? '' : iv.value.slice(colon)) });
        }
      }
    }

    var nm = svcMap.pairs['network_mode'];
    if (nm && nm.value && nm.value.kind === 'scalar' &&
        nm.value.value.indexOf('service:') === 0 && nm.value.value.slice(8) === oldName) {
      edits.push({ spot: scalarSpot(nm.value), decoded: 'service:' + newName });
    }

    // An in-file extends: a "service:" reference with no "file:" beside it.
    // One naming "file:" is reaching into another compose file, which this
    // rename cannot follow and must not guess at.
    var ext = svcMap.pairs['extends'];
    if (ext && ext.value && ext.value.kind === 'map' && !ext.value.pairs['file']) {
      var es = ext.value.pairs['service'];
      if (es && es.value && es.value.kind === 'scalar' && es.value.value === oldName) {
        edits.push({ spot: scalarSpot(es.value), decoded: newName });
      }
    }
  }

  // Rewrites every collected spot in one pass. Every construct a rename
  // touches is one per line in practice, but grouping by line and working
  // right-to-left within it is what keeps that true even if it ever is not —
  // rewriting a scalar changes the line's length, which would shift every
  // column after it if applied left-to-right against stale positions.
  function applyRenameWrites(doc, writes) {
    var byLine = {}, i;
    // Checked as one batch before any line is touched: a rename is one
    // action, so a stale spot anywhere in it must leave the whole file
    // alone rather than land the rest and skip only the bad one.
    for (i = 0; i < writes.length; i++) {
      if (spotStale(doc, writes[i].spot)) return false;
    }
    for (i = 0; i < writes.length; i++) {
      var w = writes[i];
      (byLine[w.spot.line] = byLine[w.spot.line] || []).push(w);
    }
    for (var line in byLine) {
      var list = byLine[line];
      list.sort(function (a, b) { return b.spot.col - a.spot.col; });
      var text = doc.lines[line];
      for (i = 0; i < list.length; i++) {
        var s = list[i].spot;
        text = text.slice(0, s.col) + list[i].raw + text.slice(s.col + s.len);
      }
      doc.lines[line] = text;
    }
    splice(doc, 0, 0, []);          // one re-parse for the whole batch
    return true;
  }

  /**
   * Renames a service and every depends_on / links / volumes_from /
   * network_mode / in-file-extends reference to it.
   *
   * -> { ok: true,  refs: <references rewritten, not counting the key> }
   * -> { ok: false, error: '<what to do next>' }
   *
   * Mutates doc in place on success. On refusal doc is untouched, because
   * every check below runs — and every replacement is computed — before the
   * first byte is written.
   */
  function renameService(doc, oldName, newName) {
    if (!newName || !SERVICE_NAME_RE.test(newName)) {
      return { ok: false, error: 'Service names may only contain letters, numbers, dots, underscores and hyphens — choose a different name.' };
    }
    if (!doc.root || doc.root.kind !== 'map') {
      return { ok: false, error: 'This file cannot be read as compose, so nothing can be renamed.' };
    }
    var svc = servicesMapOf(doc);
    if (!svc) {
      return { ok: false, error: 'This file lists no services, so there is nothing to rename.' };
    }
    var topPair = svc.pairs[oldName];
    if (!topPair) {
      return { ok: false, error: 'There is no service called "' + oldName + '" in this file, so it cannot be renamed.' };
    }
    // A rename to its own name is a no-op success — checked before the
    // collision test below, which would otherwise refuse it for colliding
    // with itself.
    if (newName === oldName) return { ok: true, refs: 0 };
    if (svc.pairs[newName]) {
      return { ok: false, error: 'A service called "' + newName + '" already exists — choose another name.' };
    }

    var topSpot = keySpot(topPair);
    var topRaw = emitScalar(newName, topSpot.style, true);
    if (topRaw === null) {
      return { ok: false, error: 'That name cannot be written into this file, so nothing has been changed.' };
    }

    var edits = [], i;
    for (i = 0; i < svc.keys.length; i++) {
      var p = svc.pairs[svc.keys[i]];
      if (p.value && p.value.kind === 'map') collectServiceRefs(edits, p.value, oldName, newName);
    }

    // A ticked-off section's stash is keyed by service name too, one level
    // up under x-unraid.sections — the same long-form map-key rename
    // collectServiceRefs already gives depends_on's own long form, above.
    var xu = doc.root.pairs['x-unraid'];
    var sections = xu && xu.value && xu.value.kind === 'map' ? xu.value.pairs['sections'] : null;
    if (sections && sections.value && sections.value.kind === 'map' && sections.value.pairs[oldName]) {
      edits.push({ spot: keySpot(sections.value.pairs[oldName]), decoded: newName });
    }

    var writes = [{ spot: topSpot, raw: topRaw }];
    for (i = 0; i < edits.length; i++) {
      var raw = emitScalar(edits[i].decoded, edits[i].spot.style, false);
      if (raw === null) {
        return { ok: false, error: 'One of the references to "' + oldName + '" cannot be rewritten safely, so nothing has been changed.' };
      }
      writes.push({ spot: edits[i].spot, raw: raw });
    }

    if (!applyRenameWrites(doc, writes)) {
      return { ok: false, error: 'The file changed underneath this rename, so nothing has been written — try again.' };
    }
    return { ok: true, refs: edits.length };
  }

  /* =====================================================================
   * Renaming a declaration
   * ===================================================================== */

  // Every spot a rename or removal of a declared name must account for, as
  // {spot, pre, post} — decoded := pre + newName + post, so the caller can
  // reuse the same list for any newName without re-scanning the file.
  // Modelled on collectServiceRefs, one level up: a top-level namespace
  // instead of the services: one, so what counts as "a reference" differs
  // per kind rather than being one shared shape.
  function collectDeclaredRefs(doc, kind, name) {
    var edits = [];
    var block = doc.root.pairs[kind];
    var pair = block && block.value && block.value.kind === 'map' ? block.value.pairs[name] : null;
    if (pair) edits.push({ spot: keySpot(pair) });

    var svc = servicesMapOf(doc);
    if (!svc) return edits;

    for (var si = 0; si < svc.keys.length; si++) {
      var sp = svc.pairs[svc.keys[si]];
      if (!sp.value || sp.value.kind !== 'map') continue;

      var lp = sp.value.pairs[kind];
      if (!lp || !lp.value) continue;

      // A service's networks: is either this sequence of names or, for the
      // long form that carries a fixed IPv4/hardware address, a map keyed
      // by network name — that key is a reference too.
      if (kind === 'networks' && lp.value.kind === 'map') {
        for (var ni = 0; ni < lp.value.keys.length; ni++) {
          var nk = lp.value.keys[ni];
          if (nk === name) edits.push({ spot: keySpot(lp.value.pairs[nk]) });
        }
        continue;
      }

      if (lp.value.kind !== 'seq') continue;

      for (var i = 0; i < lp.value.items.length; i++) {
        var iv = lp.value.items[i].value;
        if (!iv) continue;

        if (iv.kind === 'scalar') {
          // A volume's short form is host:container[:mode] — only the host
          // half, half of the scalar, is the reference; the container path
          // beside it must survive untouched.
          if (kind === 'volumes') {
            var s = splitPathShort(iv.value, scalarSpot(iv));
            if (s.host.spot && s.host.value === name) {
              edits.push({ spot: s.host.spot, pre: s.host.pre, post: s.host.post });
            }
          } else if (iv.value === name) {
            edits.push({ spot: scalarSpot(iv) });
          }
          continue;
        }

        // Networks' long form is a map keyed by name, handled above before
        // this loop runs at all — a sequence of maps never happens for
        // networks, so only secrets/configs/volumes reach this branch.
        if (iv.kind === 'map' && kind !== 'networks') {
          // A long-form volume only names a declared volume when its type
          // says so; a bind mount's source is a path, never this bare name.
          var typeOk = kind !== 'volumes' ||
                       (iv.pairs['type'] && iv.pairs['type'].value &&
                        iv.pairs['type'].value.kind === 'scalar' &&
                        iv.pairs['type'].value.value === 'volume');
          var src = iv.pairs['source'];
          if (typeOk && src && src.value && src.value.kind === 'scalar' && src.value.value === name) {
            edits.push({ spot: scalarSpot(src.value) });
          }
        }
      }
    }

    return edits;
  }

  /**
   * Renames a declared network, volume, secret or config, and every service
   * reference to it, in one batch — the same shape as renameService, one
   * level up. Renaming db_data without also rewriting db's volume line gives
   * a file that no longer starts.
   *
   * -> { ok: true,  refs: <references rewritten, not counting the key> }
   * -> { ok: false, error: '<what to do next>' }
   */
  function renameDeclared(doc, kind, name, newName) {
    if (!newName || !SERVICE_NAME_RE.test(newName)) {
      return { ok: false, error: 'Names may only contain letters, numbers, dots, underscores and hyphens — choose a different name.' };
    }
    if (!doc.root || doc.root.kind !== 'map') {
      return { ok: false, error: 'This file cannot be read as compose, so nothing can be renamed.' };
    }
    var block = doc.root.pairs[kind];
    if (!block || !block.value || block.value.kind !== 'map') {
      return { ok: false, error: 'This file declares no ' + FROM_WORD[kind] + 's, so there is nothing to rename.' };
    }
    var pair = block.value.pairs[name];
    if (!pair) {
      return { ok: false, error: 'There is no ' + FROM_WORD[kind] + ' called "' + name + '" in this file, so it cannot be renamed.' };
    }
    // A rename to its own name is a no-op success, checked before the
    // collision test below, which would otherwise refuse it for colliding
    // with itself.
    if (newName === name) return { ok: true, refs: 0 };
    if (block.value.pairs[newName]) {
      return { ok: false, error: 'A ' + FROM_WORD[kind] + ' called "' + newName + '" already exists — choose another name.' };
    }

    var refs = collectDeclaredRefs(doc, kind, name);
    var writes = [], i;
    for (i = 0; i < refs.length; i++) {
      var e = refs[i];
      var decoded = (e.pre || '') + newName + (e.post || '');
      var raw = emitScalar(decoded, e.spot.style, e.spot.isKey);
      if (raw === null) {
        return { ok: false, error: 'One of the references to "' + name + '" cannot be rewritten safely, so nothing has been changed.' };
      }
      writes.push({ spot: e.spot, raw: raw });
    }

    if (!applyRenameWrites(doc, writes)) {
      return { ok: false, error: 'The file changed underneath this rename, so nothing has been written — try again.' };
    }
    // refs always carries the declaration's own key as its first entry, so
    // the count reported here excludes it, matching renameService.
    return { ok: true, refs: refs.length - 1 };
  }

  /* =====================================================================
   * Text search
   *
   * Lives here rather than in stacks.js for two reasons: this is the only
   * file the test harness under tests/ can reach at all (there is no browser
   * on the dev machine, so anything written straight into stacks.js cannot
   * be exercised by an automated test), and this file already owns
   * offset-to-line arithmetic — see lineAtOffset() above, which walks a
   * doc's own line-start table. searchMatches() builds that same table
   * itself, from plain text rather than a parsed doc, since a search runs
   * over the editor's raw buffer before (or instead of) a successful parse.
   * ===================================================================== */

  // searchMatches(text, needle, opts) -> [{ start, end, line, col }], ordered
  // by start. opts is { caseSensitive, regex }; a missing opts is both false.
  //
  // Never throws. An invalid regex — expected far more often than not, since
  // the user is typing it keystroke by keystroke — comes back as [], not an
  // error. A zero-length match (e.g. "a*" or "^") is never reported: it would
  // highlight nothing and give a replace nothing to replace, and a naive scan
  // that emits one never moves past it, so the scan instead steps one
  // character further and carries on. Capped at 5000 matches so a pattern
  // like "." over a large file cannot build an unbounded array nobody reads.
  function searchMatches(text, needle, opts) {
    try {
      if (typeof text !== 'string' || !needle) return [];
      opts = opts || {};
      var caseSensitive = !!opts.caseSensitive;

      // Line-start offsets, walked once up front rather than re-scanning the
      // text for every match — the same trade lineAtOffset's caller makes,
      // just built here instead of read off a doc.
      var lineStart = [0];
      for (var i = 0; i < text.length; i++) {
        if (text.charCodeAt(i) === 10) lineStart.push(i + 1);
      }

      function locate(offset) {
        var lo = 0, hi = lineStart.length - 1;
        while (lo < hi) {
          var mid = (lo + hi + 1) >> 1;
          if (lineStart[mid] <= offset) lo = mid; else hi = mid - 1;
        }
        return { line: lo, col: offset - lineStart[lo] };
      }

      var out = [];

      if (opts.regex) {
        var re;
        try {
          // 'm' as well as 'g': in a code editor ^ and $ are expected to mean
          // the start and end of a LINE, which is how every editor with a
          // regex search behaves. Without it ^services matches only if the
          // file opens with it, which reads as the search being broken.
          re = new RegExp(needle, caseSensitive ? 'gm' : 'gim');
        } catch (e) {
          return [];
        }
        var pos = 0;
        while (pos <= text.length && out.length < 5000) {
          re.lastIndex = pos;
          var m = re.exec(text);
          if (!m) break;
          if (m[0].length === 0) { pos = m.index + 1; continue; }   // see comment above
          var loc = locate(m.index);
          out.push({ start: m.index, end: m.index + m[0].length, line: loc.line, col: loc.col });
          pos = m.index + m[0].length;
        }
        return out;
      }

      // Plain substring search: indexOf in a loop rather than escaping the
      // needle into a RegExp, which is both slower and has more ways to go
      // wrong for a case that is only ever a fixed string.
      var hay = caseSensitive ? text : text.toLowerCase();
      var pin = caseSensitive ? needle : needle.toLowerCase();
      var at = 0;
      while (out.length < 5000) {
        var idx = hay.indexOf(pin, at);
        if (idx < 0) break;
        var l = locate(idx);
        out.push({ start: idx, end: idx + pin.length, line: l.line, col: l.col });
        at = idx + pin.length;   // non-overlapping: resume after this match
      }
      return out;
    } catch (e) {
      return [];
    }
  }

  /* =====================================================================
   * Syntax highlighting
   *
   * A one-line-at-a-time tokeniser for the editor's overlay: highlight(line,
   * carry) returns {html, carry}. It is deliberately NOT built on parse() —
   * that walks a whole file and seals anything it cannot safely rewrite,
   * whereas every line here has to produce *something* colourable even
   * inside a sealed region, because the editor still has to show it. It
   * does reuse classify() and splitComment(), the two line-shaped pieces
   * parse() itself is built from, rather than inventing a second reading of
   * the same syntax.
   *
   * carry is one of exactly three shapes, chosen so the caller can compare
   * two with !==: '' (nothing open), 'block:<n>' (inside a block scalar
   * whose owning key sits at indent <n>), 'flow:<n>' (inside a [ ] or { }
   * left open at end of line, <n> = bracket depth). Nothing else needs
   * cross-line state — a quoted string left open across lines is real YAML
   * but rare enough, and unimportant enough once it happens, that it is
   * coloured as one best-effort span on its own line and the next line
   * starts fresh; the alternative is a fourth carry shape for a case that
   * does not come up in a compose file.
   *
   * THE INVARIANT: strip the tags from html and decode &amp; &lt; &gt; and
   * the result must be `line`, character for character. Every function
   * below is written to consume exactly the text it is handed and account
   * for all of it, which is what makes that true without a second pass to
   * check it.
   * ===================================================================== */

  var BOOL_RE = /^(?:true|false|yes|no|on|off|null|~)$/i;
  var NUM_RE  = /^[-+]?(?:\d+\.?\d*|\.\d+)(?:[eE][-+]?\d+)?$/;
  var BLOCK_INDICATOR_RE = /^[|>][+\-]?[0-9]*/;
  var TOKEN_RE = /^\S+/;
  var LEAD_WS_RE = /^[ \t]*/;
  var TRAIL_WS_RE = /[ \t]*$/;

  function escapeHtml(s) {
    return s.replace(/[&<>]/g, function (c) {
      return c === '&' ? '&amp;' : c === '<' ? '&lt;' : '&gt;';
    });
  }

  function wrapSpan(kind, text) {
    return '<span class="staxx-t--' + kind + '">' + escapeHtml(text) + '</span>';
  }

  // pieces is an array of [kind, text] tuples that together cover the whole
  // input exactly once. Empty tuples are dropped rather than emitted as a
  // zero-width span — harmless either way, but this keeps the output small.
  function piecesToHtml(pieces) {
    var out = [];
    for (var i = 0; i < pieces.length; i++) {
      if (pieces[i][1] === '') continue;
      out.push(wrapSpan(pieces[i][0], pieces[i][1]));
    }
    return out.join('');
  }

  // Splits text into 'var' spans for ${...} and $NAME, and 'str' for
  // everything between them. '$$' is a literal dollar (compose's own escape
  // for one), so it is left inside the surrounding 'str' text rather than
  // starting a var span.
  function splitVars(text) {
    var out = [], start = 0, i = 0, n = text.length;
    while (i < n) {
      if (text.charAt(i) !== '$') { i++; continue; }
      if (text.charAt(i + 1) === '$') { i += 2; continue; }
      if (text.charAt(i + 1) === '{') {
        var close = text.indexOf('}', i + 2);
        var end = close < 0 ? n : close + 1;
        if (i > start) out.push(['str', text.slice(start, i)]);
        out.push(['var', text.slice(i, end)]);
        i = end; start = i; continue;
      }
      if (/[A-Za-z_]/.test(text.charAt(i + 1) || '')) {
        var j = i + 1;
        while (j < n && /[A-Za-z0-9_]/.test(text.charAt(j))) j++;
        if (i > start) out.push(['str', text.slice(start, i)]);
        out.push(['var', text.slice(i, j)]);
        i = j; start = i; continue;
      }
      i++;      // a lone '$' followed by nothing that reads as a name
    }
    if (start < n) out.push(['str', text.slice(start)]);
    return out;
  }

  // A trailing whitespace-then-comment tail, already split off a value by
  // splitComment (whose .comment field always includes that leading gap) —
  // or a raw tail from after a quote or block indicator, where a '#' may not
  // be present at all. Either way the gap is plain text and only a genuine
  // '#...' run is the comment span.
  function tailPieces(s) {
    if (s === '') return [];
    var ws = LEAD_WS_RE.exec(s)[0];
    var rest = s.slice(ws.length);
    var out = [];
    if (ws) out.push(['text', ws]);
    if (rest === '') return out;
    out.push([rest.charAt(0) === '#' ? 'comment' : 'text', rest]);
    return out;
  }

  // A plain (unquoted) scalar: whole-value bool/num, else text with any
  // ${...}/$NAME split out, then whatever trailing comment splitComment finds.
  function scanScalarTail(text) {
    if (text === '') return [];
    var sc = splitComment(text);
    var pieces = [];
    if (sc.value !== '') {
      var trail = TRAIL_WS_RE.exec(sc.value)[0];
      var core = trail.length ? sc.value.slice(0, sc.value.length - trail.length) : sc.value;
      if (core === '') {
        pieces.push(['text', sc.value]);
      } else if (BOOL_RE.test(core)) {
        pieces.push(['bool', core]);
        if (trail) pieces.push(['text', trail]);
      } else if (NUM_RE.test(core)) {
        pieces.push(['num', core]);
        if (trail) pieces.push(['text', trail]);
      } else {
        pieces = pieces.concat(splitVars(core));
        if (trail) pieces.push(['text', trail]);
      }
    }
    return pieces.concat(tailPieces(sc.comment));
  }

  // A single quoted token starting at text.charAt(i). Returns null if it
  // never closes on this line — a genuine multi-line quoted scalar, which is
  // left as one best-effort 'str' span by the caller rather than growing a
  // fourth carry shape for it (see the section comment above).
  function scanQuotedToken(text, i) {
    var end = quotedEnd(text, i);
    if (end < 0) return null;
    // The quotes themselves are part of the 'str' span; only a real
    // ${...}/$NAME inside gets split out, same as an unquoted value.
    return { end: end + 1, pieces: splitVars(text.slice(i, end + 1)) };
  }

  function classifyBareToken(tok) {
    if (tok === '') return [];
    if (BOOL_RE.test(tok)) return [['bool', tok]];
    if (NUM_RE.test(tok)) return [['num', tok]];
    return splitVars(tok);
  }

  // Tokenises `text` as flow-collection content starting at bracket depth
  // `depth`, used both to open a [ ] / { } value and to carry on across a
  // following line. Comments, quoted strings and ${...} all still apply
  // inside a flow collection, so this does not reduce to a dumber scan.
  function scanFlow(text, depth) {
    var out = [], i = 0, n = text.length;
    while (i < n) {
      var ch = text.charAt(i);
      if (ch === ' ' || ch === '\t') {
        var j = i;
        while (j < n && (text.charAt(j) === ' ' || text.charAt(j) === '\t')) j++;
        out.push(['text', text.slice(i, j)]); i = j; continue;
      }
      if (ch === '#' && (i === 0 || text.charAt(i - 1) === ' ' || text.charAt(i - 1) === '\t')) {
        out.push(['comment', text.slice(i)]); i = n; continue;
      }
      if (ch === '[' || ch === '{') { depth++; out.push(['punct', ch]); i++; continue; }
      if (ch === ']' || ch === '}') { if (depth > 0) depth--; out.push(['punct', ch]); i++; continue; }
      if (ch === ',') { out.push(['punct', ch]); i++; continue; }
      if (ch === '"' || ch === "'") {
        var q = scanQuotedToken(text, i);
        if (q) { out.push.apply(out, q.pieces); i = q.end; continue; }
        out.push(['str', text.slice(i)]); i = n; continue;
      }
      var k = i;
      while (k < n) {
        var c2 = text.charAt(k);
        if (c2 === ' ' || c2 === '\t' || c2 === '[' || c2 === ']' || c2 === '{' || c2 === '}' ||
            c2 === ',' || c2 === '"' || c2 === "'") break;
        if (c2 === '#' && (text.charAt(k - 1) === ' ' || text.charAt(k - 1) === '\t')) break;
        k++;
      }
      out.push.apply(out, classifyBareToken(text.slice(i, k)));
      i = k;
    }
    return { pieces: out, depth: depth };
  }

  // Colours one value, from `col` to end of line — whatever compose shape it
  // turns out to be (quoted or plain scalar, block scalar opener, flow
  // collection, anchor/alias/tag). `ownerIndent` is what a block scalar
  // opened here carries forward: the indent of the key or sequence item this
  // value belongs to, exactly as scanValue()'s own ownerIndent parameter
  // means it above.
  function renderValueArea(line, col, ownerIndent) {
    var text = line.slice(col);
    if (text === '') return { pieces: [], carry: '' };
    var head = text.charAt(0);

    if (head === '|' || head === '>') {
      var ind = BLOCK_INDICATOR_RE.exec(text)[0];
      return {
        pieces: [['text', ind]].concat(tailPieces(text.slice(ind.length))),
        carry: 'block:' + ownerIndent
      };
    }

    // '&anchor', '*alias' and '!tag'/'!!tag' all read as one opaque token to
    // the parser proper (scanValue seals each of them), so here they are one
    // 'anchor' span each; anything after the token on the same line is rare
    // enough (an anchored value written beside its own anchor) that it is
    // coloured as a plain scalar tail rather than re-run through this same
    // dispatch a second time.
    if (head === '&' || head === '*' || head === '!') {
      var tok = TOKEN_RE.exec(text)[0];
      return { pieces: [['anchor', tok]].concat(scanScalarTail(text.slice(tok.length))), carry: '' };
    }

    if (head === '[' || head === '{') {
      var fr = scanFlow(text, 0);
      return { pieces: fr.pieces, carry: fr.depth > 0 ? 'flow:' + fr.depth : '' };
    }

    if (head === '"' || head === "'") {
      var q = scanQuotedToken(text, 0);
      if (!q) return { pieces: [['str', text]], carry: '' };   // unterminated: best effort
      return { pieces: q.pieces.concat(tailPieces(text.slice(q.end))), carry: '' };
    }

    return { pieces: scanScalarTail(text), carry: '' };
  }

  // Renders a key line (top-level, or a key sitting beside a sequence dash —
  // `k` is either way a classify()-shaped object with keyRaw/key/valueCol).
  // `pieces` already holds whatever came before the key (the line's indent).
  function renderKeyLine(line, k, pieces) {
    // The merge key itself is one of the constructs the anchor kind covers,
    // not an ordinary mapping key — see the KIND table in the caller's
    // contract.
    pieces.push([k.key === '<<' ? 'anchor' : 'key', k.keyRaw]);

    var afterKey = k.indent + k.keyRaw.length;
    var colon = afterKey;
    while (colon < line.length && line.charAt(colon) !== ':') colon++;
    if (colon > afterKey) pieces.push(['text', line.slice(afterKey, colon)]);
    if (colon < line.length) pieces.push(['punct', ':']);

    if (k.valueCol < 0) {
      return { html: piecesToHtml(pieces.concat(tailPieces(line.slice(colon + 1)))), carry: '' };
    }

    if (k.valueCol > colon + 1) pieces.push(['text', line.slice(colon + 1, k.valueCol)]);
    var v = renderValueArea(line, k.valueCol, k.indent);
    return { html: piecesToHtml(pieces.concat(v.pieces)), carry: v.carry };
  }

  // The classified content beside a dash — a nested key (classifyAt already
  // reads "- image: alpine" as a key at the content column), a comment, or
  // anything else, which is a value read at the sequence item's own indent
  // (scanValue's real ownerIndent for a bare item — see parseItem — is the
  // dash's indent, not the content column, which is why `ownerIndent` is
  // threaded through rather than reusing sub.indent).
  function renderSeqSub(line, sub, pieces, ownerIndent) {
    if (sub.kind === 'comment') {
      return { html: piecesToHtml(pieces.concat([['comment', line.slice(sub.indent)]])), carry: '' };
    }
    if (sub.kind === 'key') return renderKeyLine(line, sub, pieces);
    var v = renderValueArea(line, sub.indent, ownerIndent);
    return { html: piecesToHtml(pieces.concat(v.pieces)), carry: v.carry };
  }

  function renderNormalLine(line) {
    var c = classify(line, 0);
    var pieces = [];

    if (c.kind === 'blank') return { html: piecesToHtml([['text', line]]), carry: '' };

    // Its own kind, not 'text', purely so the editor can hang indent guides on
    // it. Drawn as a background on the pane instead they run the full width of
    // every line and strike through the middle of comment prose; on this span
    // they stop where the indentation does, which is what an indent guide is.
    if (c.indent) pieces.push(['indent', line.slice(0, c.indent)]);

    if (c.kind === 'comment') {
      return { html: piecesToHtml(pieces.concat([['comment', line.slice(c.indent)]])), carry: '' };
    }

    if (c.kind === 'seq') {
      pieces.push(['punct', '-']);
      if (!c.sub) {
        var afterDash = line.slice(c.indent + 1);
        if (afterDash) pieces.push(['text', afterDash]);
        return { html: piecesToHtml(pieces), carry: '' };
      }
      if (c.contentCol > c.indent + 1) pieces.push(['text', line.slice(c.indent + 1, c.contentCol)]);
      return renderSeqSub(line, c.sub, pieces, c.indent);
    }

    if (c.kind === 'key') return renderKeyLine(line, c, pieces);

    // 'other': no recognisable structure (a bare document scalar, a
    // malformed line, a '---' marker). Coloured as a value with nowhere in
    // particular to belong, same fallback the rest of the parser gives it.
    var v = renderValueArea(line, c.indent, c.indent);
    return { html: piecesToHtml(pieces.concat(v.pieces)), carry: v.carry };
  }

  // API.highlight — see the section comment above for the carry contract.
  // Never throws: anything this cannot make sense of comes back as one
  // 'text' span holding the escaped line, because an editor that stops
  // colouring is a nuisance and one that throws is a dead page.
  function highlight(line, carry) {
    try {
      carry = carry || '';
      if (carry.charAt(0) === 'b') {
        var n = parseInt(carry.slice(6), 10);
        var bc = classify(line, 0);
        if (bc.kind === 'blank' || bc.indent > n) {
          return { html: line === '' ? '' : wrapSpan('text', line), carry: carry };
        }
        return renderNormalLine(line);       // back to (or above) the owning indent: the block ends here
      }
      if (carry.charAt(0) === 'f') {
        var fr = scanFlow(line, parseInt(carry.slice(5), 10));
        return { html: piecesToHtml(fr.pieces), carry: fr.depth > 0 ? 'flow:' + fr.depth : '' };
      }
      return renderNormalLine(line);
    } catch (e) {
      return { html: line === '' ? '' : wrapSpan('text', line), carry: '' };
    }
  }

  /* =====================================================================
   * Linting
   *
   * A read-only second pass over an already-parsed doc: nothing here edits
   * the file, so it can run after every keystroke without any of the care
   * splice()/writeScalar() take. Two kinds of thing are worth a line in the
   * gutter — a construct the parser genuinely could not read (an error), and
   * a key that is not a real compose setting (a warning) — everything else
   * (an anchor, a flow list, a block scalar...) is an ordinary construct this
   * parser chooses not to edit in place, not a fault in the file, and stays
   * silent here.
   * ===================================================================== */

  // A short, iterative Levenshtein distance for "did you mean" — only ever
  // run over short key names, so there is no reason to reach for anything
  // cleverer than the textbook one-row version.
  function levenshtein(a, b) {
    var m = a.length, n = b.length, i, j, row = [];
    for (j = 0; j <= n; j++) row[j] = j;
    for (i = 1; i <= m; i++) {
      var prev = row[0];
      row[0] = i;
      for (j = 1; j <= n; j++) {
        var tmp = row[j];
        row[j] = a.charAt(i - 1) === b.charAt(j - 1) ? prev : 1 + Math.min(prev, row[j], row[j - 1]);
        prev = tmp;
      }
    }
    return row[n];
  }

  // The nearest real key within edit distance 2 — offered only once the typo
  // itself is at least 4 characters, since below that almost any word is
  // within 2 of something and the suggestion stops meaning anything.
  function nearestKey(key, list) {
    if (key.length < 4) return null;
    var best = null, bestDist = 3;
    for (var i = 0; i < list.length; i++) {
      var d = levenshtein(key, list[i]);
      if (d < bestDist) { bestDist = d; best = list[i]; }
    }
    return best;
  }

  function unknownKeyMessage(key, list) {
    var near = nearestKey(key, list);
    return near
      ? 'The key "' + key + '" is not a compose setting. Did you mean "' + near + '"?'
      : 'The key "' + key + '" is not a compose setting, so Docker will ignore it.';
  }

  // A key is only judged when it reads as an ordinary identifier — letters,
  // digits, underscores. A quoted key holding spaces or punctuation is
  // exotic enough that guessing at it would be more likely to mislead than
  // help, so it is left alone rather than risking a false alarm.
  var KEY_TEXT_RE = /^[A-Za-z_][A-Za-z0-9_]*$/;

  // Our own metadata key. Compose ignores every key beginning 'x-' without
  // looking inside it, so a misspelling here produces a perfectly valid file
  // whose settings this plugin then never reads — and the failure has no
  // symptom beyond a form that looks oddly empty, which is why it needs
  // saying out loud rather than leaving to be discovered.
  var META_KEY = 'x-unraid';

  // Only a NEAR miss is judged. An 'x-' key that is nothing like ours is
  // somebody's own shared block ('x-common: &common'), which is ordinary
  // compose and none of our business. Compared in lower case because a
  // capitalised key is the same trap: YAML key names are case-sensitive,
  // which is not obvious to anyone who has not been bitten by it.
  function metaKeyTypo(key) {
    var lower = key.toLowerCase();
    if (key === META_KEY || lower.slice(0, 2) !== 'x-') return false;
    return levenshtein(lower, META_KEY) <= 2;
  }

  function metaTypoMessage(key) {
    if (key.toLowerCase() === META_KEY) {
      return 'The key "' + key + '" differs from "' + META_KEY + '" only in capitals, and key ' +
             'names are case-sensitive, so none of the settings inside it are being read. ' +
             'Write it in lower case.';
    }
    return 'The key "' + key + '" looks like a misspelling of "' + META_KEY + '". Compose ignores ' +
           'anything starting with "x-", so the file itself is fine — but none of the settings ' +
           'inside this block are being read. Rename it to "' + META_KEY + '".';
  }

  // Pushes one warning per key in `map` that is not in `specSet` — used at
  // the two levels the schema lets us be sure about: top level, and directly
  // under a service, which are also the two places `x-unraid` may appear.
  // '<<' is YAML's merge key, not a compose setting, and is skipped. So are
  // 'x-' keys, which are valid everywhere and are the whole basis of this
  // project's metadata — except for one that reads as a misspelling of ours.
  function checkSpecKeys(map, specSet, specList, add) {
    for (var i = 0; i < map.keys.length; i++) {
      var key = map.keys[i];
      if (typeof key !== 'string' || key === '<<') continue;
      // Ahead of KEY_TEXT_RE below, which rejects the hyphen every 'x-' key
      // has — tested the other way round, this branch would never run.
      //
      // Matched without regard to case, so 'X-Unraid' reaches the check
      // rather than being dropped by KEY_TEXT_RE and silently waved through.
      // Compose's own extension prefix is lower case, so a capitalised one is
      // not a valid extension key either way; ours is the more useful thing
      // to say about it.
      if (key.slice(0, 2).toLowerCase() === 'x-') {
        if (metaKeyTypo(key)) add(map.pairs[key].start, 'warn', metaTypoMessage(key));
        continue;
      }
      if (!KEY_TEXT_RE.test(key)) continue;
      if (specSet[key]) continue;
      add(map.pairs[key].start, 'warn', unknownKeyMessage(key, specList));
    }
  }

  // The two service-level keys compose's schema types as a plain string
  // rather than a closed enum (PLAN_20's measurement is what narrowed this
  // to just these two). restart's list is closed: anything else is silently
  // ignored by Docker and the container just never restarts again, with
  // nothing to say why. network_mode stays open, because a bare word may be
  // a real docker network on this server (br0, br0.100) that no list of
  // ours could ever know about — so it only warns on a near-miss of the
  // three built-in values, via the same edit-distance test nearestKey()
  // already runs, and never on an unrecognised word.
  var RESTART_VALUES = ['no', 'always', 'unless-stopped', 'on-failure'];
  var NETWORK_MODE_VALUES = ['host', 'none', 'bridge'];

  // English-join a short list — "a, b or c" — so the accepted-values
  // sentence is built from the list itself rather than typed out by hand
  // and left to drift the day the list changes.
  function joinOr(list) {
    if (list.length < 2) return list[0] || '';
    return list.slice(0, -1).join(', ') + ' or ' + list[list.length - 1];
  }

  // A scalar pair's value, or null when there is nothing safe to judge: no
  // such key, a sealed anchor/alias (kind !== 'scalar'), an empty string, or
  // one that reaches into a variable defined outside the file — a value we
  // cannot see the real contents of has no business being called a typo.
  function specScalar(map, key) {
    var pair = map.pairs[key];
    if (!pair || !pair.value || pair.value.kind !== 'scalar') return null;
    var v = pair.value.value;
    if (!v || interpolates(v)) return null;
    return { start: pair.start, value: v };
  }

  // restart: and network_mode: — see the comment above RESTART_VALUES for
  // why each is judged differently. Always 'warn': a wrong value here still
  // leaves a working container, just not the one the file describes.
  //
  // `realNets` is the server's own docker network names, passed down from the
  // page once netLoad() has them. Without it a network genuinely called "node"
  // reads as a typo of "none" — one edit apart — and the file is perfectly
  // correct. A name the server confirms is never second-guessed.
  function checkSpecValues(map, add, realNets) {
    var r = specScalar(map, 'restart');
    if (r && RESTART_VALUES.indexOf(r.value) < 0 && !/^on-failure:\d+$/.test(r.value)) {
      var rNear = nearestKey(r.value, RESTART_VALUES);
      add(r.start, 'warn', rNear
        ? '"' + r.value + '" is not one of the values restart accepts. Did you mean "' + rNear + '"?'
        : '"' + r.value + '" is not one of the values restart accepts. It accepts ' + joinOr(RESTART_VALUES) + '.');
    }

    // No list means the server has not said what networks it has yet, which is
    // not the same as "it has none" — so network_mode is left alone entirely
    // rather than judged against three built-in names. netLoad()'s reply
    // triggers a redraw, so the check simply starts a moment later.
    if (!realNets) return;

    var n = specScalar(map, 'network_mode');
    if (n && NETWORK_MODE_VALUES.indexOf(n.value) < 0 && !/^(service|container):/.test(n.value)
        && realNets.indexOf(n.value) < 0) {
      var nNear = nearestKey(n.value, NETWORK_MODE_VALUES);
      if (nNear) {
        add(n.start, 'warn', '"' + n.value + '" is not one of the values network_mode accepts. Did you mean "' + nNear + '"?');
      }
    }
  }

  // Seal reasons severe enough to call the file itself unreadable, rather
  // than merely locking the one value they cover — see the section comment
  // above for why every other seal reason stays silent here.
  var LINT_ERROR_REASONS = { 'tab-indent': 1, 'directive': 1, 'multi-doc': 1, 'unparsable': 1 };

  function sealErrorMessage(reason) {
    if (reason === 'tab-indent') {
      return 'This file is indented with tabs, which YAML does not allow. Replace the tabs with spaces.';
    }
    if (reason === 'directive') {
      return 'This file uses a YAML directive (%YAML or %TAG), which the form cannot read. Use the Compose view to edit it.';
    }
    if (reason === 'multi-doc') {
      return 'This file holds more than one YAML document, which the form cannot read. Use the Compose view to edit it.';
    }
    return 'This part of the file is written in a way that cannot be read as YAML, so Docker is likely to reject it.';
  }

  /**
   * lineOfPath(doc, path) -> 0-based line, or -1
   *
   * Compose's schema complaints name a path rather than a line — "validating
   * your compose file: services.web.pull_policy 'alwyas' does not match …" —
   * so without this they can only be shown in the status bar, where they are
   * easy to miss. Walking the path back to a line puts the mark on the line
   * that is actually wrong.
   *
   * Segments are matched longest-first, because a service may legitimately be
   * called something like "my.app" and a naive split on '.' would walk past
   * it. A segment that cannot be found stops the walk and returns the deepest
   * parent reached: pointing at the enclosing block is honest, whereas
   * guessing a line is not.
   */
  function lineOfPath(doc, path) {
    if (!doc || !doc.root || doc.root.kind !== 'map' || !path) return -1;

    var parts = String(path).split('.');
    var map = doc.root, at = -1, i = 0;

    while (i < parts.length && map && map.kind === 'map') {
      var pair = null, used = 0;
      for (var take = parts.length - i; take >= 1; take--) {
        var key = parts.slice(i, i + take).join('.');
        if (map.pairs[key]) { pair = map.pairs[key]; used = take; break; }
      }
      if (!pair) break;
      at = pair.start;
      i += used;
      map = pair.value;
    }
    return at;
  }

  /**
   * lint(doc, realNets) -> [{ line, level: 'error'|'warn', message }]
   *
   * `realNets` is the docker network names this server actually has, so a
   * network_mode naming one of them is never mistaken for a typo. Omitting it
   * means "not known yet" — which is not the same as "there are none" — and
   * switches the network_mode check off rather than letting it guess.
   *
   * `line` is 0-based; -1 would mean a problem with the file as a whole, but
   * every check here already has a real line to point at. Sorted ascending,
   * at most one entry per line — several problems on the same line are
   * joined with a space, keeping 'error' over 'warn' if both occur.
   *
   * Never throws: wrapped so any internal failure returns [] rather than
   * risking a linter that can kill the editor being worse than one that
   * quietly says nothing.
   */
  function lint(doc, realNets) {
    try {
      var byLine = {};
      function add(line, level, message) {
        var cur = byLine[line];
        if (!cur) { byLine[line] = { level: level, parts: [message] }; return; }
        cur.parts.push(message);
        if (level === 'error') cur.level = 'error';
      }

      var sealed = (doc && doc.sealed) || [];
      for (var si = 0; si < sealed.length; si++) {
        if (LINT_ERROR_REASONS[sealed[si].reason]) {
          add(sealed[si].start, 'error', sealErrorMessage(sealed[si].reason));
        }
      }

      // Duplicate keys — parse() already found these; reused, not re-detected.
      var warnings = (doc && doc.warnings) || [];
      for (var wi = 0; wi < warnings.length; wi++) {
        add(warnings[wi].line, 'warn', warnings[wi].message);
      }

      if (doc && doc.root && doc.root.kind === 'map') {
        checkSpecKeys(doc.root, TOP_SPEC_SET, TOP_SPEC_KEYS, add);

        var svc = servicesMapOf(doc);
        if (svc) {
          for (var i = 0; i < svc.keys.length; i++) {
            var p = svc.pairs[svc.keys[i]];
            // A service written in a way this parser cannot open at all
            // (kind !== 'map') has no keys to check — that is what "skip
            // anything inside a sealed region" means here.
            if (p.value && p.value.kind === 'map') {
              checkSpecKeys(p.value, SERVICE_SPEC_SET, SERVICE_SPEC_KEYS, add);
              checkSpecValues(p.value, add, realNets);
            }
          }
        }
      }

      var out = [];
      for (var line in byLine) {
        if (!byLine.hasOwnProperty(line)) continue;
        out.push({ line: parseInt(line, 10), level: byLine[line].level, message: byLine[line].parts.join(' ') });
      }
      out.sort(function (a, b) { return a.line - b.line; });
      return out;
    } catch (e) {
      return [];
    }
  }

  /* =====================================================================
   * Key suggestions and descriptions
   *
   * Autocomplete for the raw-YAML editor, and the hover text that goes with
   * it. Both work from the raw text and never call parse() — the file is
   * mid-edit exactly when a suggestion is wanted, which is when parse() has
   * the least to say about it. classify() alone is enough: walking upward
   * through smaller and smaller indents, using only what it reports about
   * each line, rebuilds a key's ancestry without ever needing a tree.
   * ===================================================================== */

  // build:'s own sub-keys. Kept separate from LEAVES on purpose: LEAVES is
  // read by harvestLeaves() to decide which FORM FIELDS every service gets,
  // whether or not the file has them (see the comment there) — adding
  // 'build' to it would silently give every service new build.* fields
  // nobody asked for. This table is read only by keyInfo()/suggestionContext()
  // below.
  var BUILD_LEAVES = {
    context:             'Build context',
    dockerfile:          'Dockerfile path',
    args:                'Build arguments',
    target:              'Build stage',
    cache_from:          'Cache sources',
    cache_to:            'Cache export',
    network:             'Build network',
    platforms:           'Platforms',
    shm_size:            'Shared memory size',
    privileged:          'Privileged build',
    pull:                'Always pull base images',
    labels:              'Image labels',
    secrets:             'Build secrets',
    ssh:                 'SSH access',
    additional_contexts: 'Extra build contexts',
    no_cache:            'Ignore build cache',
    isolation:           'Isolation',
    extra_hosts:         'Extra hosts',
    tags:                'Extra image tags',
    ulimits:             'Build ulimits'
  };

  // deploy:'s own direct children. Split from LEAVES.deploy for exactly the
  // reason BUILD_LEAVES is split from LEAVES above: LEAVES.deploy holds the
  // four dotted paths harvestLeaves() turns into form fields, so adding
  // 'mode' or 'replicas' there would silently give every service new fields
  // nobody asked for. This table is read only by keyInfo()/suggestionContext()
  // below.
  var DEPLOY_LEAVES = {
    mode:            'Replication mode',
    replicas:        'Number of copies',
    labels:          'Deployment labels',
    endpoint_mode:   'Endpoint mode',
    placement:       'Placement',
    resources:       'Resource limits',
    restart_policy:  'Restart policy (swarm)',
    rollback_config: 'Rollback settings',
    update_config:   'Update settings'
  };

  // Two blocks under deploy: with identical shape — a rolling update's
  // settings and the settings used to roll one back — so one key list
  // serves both rather than being written out twice.
  var RESTART_POLICY_KEYS = ['condition', 'delay', 'max_attempts', 'window'];
  var UPDATE_CONFIG_KEYS  = ['parallelism', 'delay', 'failure_action', 'monitor', 'max_failure_ratio', 'order'];

  // logging.options is a free-form map — a logging driver may accept any
  // option at all — so this is a hint offered at the caret, not a closed
  // list the way the other tables here are.
  var LOGGING_OPTIONS_KEYS = ['mode', 'max-size', 'max-file', 'tag', 'labels', 'env'];

  // A long-form dependency's own keys — DEPENDS_LEAVES (:710) plus
  // condition, which lives apart from it because helpGaps() checks it
  // separately too. Read only by suggestionContext() below.
  var DEPENDS_KEYS = ['restart', 'required', 'condition'];

  // The declaration keys the compose specification actually allows, kept
  // apart from DECL_LEAVES for the same reason DEPLOY_LEAVES is kept apart
  // from LEAVES.deploy: DECL_LEAVES also drives which fold rows the form
  // renders, so adding a key here must never touch it. Read only by
  // suggestionContext() below.
  var DECL_SPEC_KEYS = {
    networks: ['driver', 'driver_opts', 'attachable', 'enable_ipv6', 'external', 'internal', 'ipam', 'labels', 'name'],
    volumes:  ['driver', 'driver_opts', 'external', 'labels', 'name'],
    secrets:  ['file', 'environment', 'external', 'name'],
    configs:  ['file', 'environment', 'external', 'name']
  };

  // PLAN_15 phase 1: the allowed-value lists a dropdown offers, moved out of
  // stacks.js so the Compose pane's editor can read them too (stacks.js has
  // no way to reach anything in a browser-only IIFE, and this file is the
  // only half of the two that a Node test can load). One entry per
  // vocabulary id, each a [value, label] list in the exact order the
  // dropdown shows it.
  //
  // Four lists that lived beside these in stacks.js's CHOICES table did NOT
  // move here, on purpose:
  //   - healthcheck.test's mode (shell/cmd/none) — words readTest()/
  //     writeTest() invented for the dropdown; the file itself says
  //     CMD-SHELL, not "shell". Not a compose value.
  //   - a SHORT-form port's protocol and a SHORT-form volume's mode — the
  //     value carries its own separator ('', '/udp', ':ro'), so choosing
  //     "nothing" writes the separator away too. Meaningless as text in an
  //     editor. (The long form spells the protocol out as its own bare-word
  //     line with no separator to carry, so it draws on 'protocol' below.)
  //   - the eight BOOL_CHOICES wordings — the values true/false move below
  //     as 'boolean', but privileged's true/false labels are form prose about
  //     one specific setting, not a compose vocabulary.
  //
  // A label is always the value itself, nothing appended: what the dropdown
  // shows must be exactly what the file ends up holding, or picking an
  // option stops teaching anyone what their compose file says. Any
  // explanation of what a value does belongs behind the field's own help
  // button, not in the option text.
  var VOCAB = {
    restart: [
      ['no',             'no'],
      ['always',         'always'],
      ['unless-stopped', 'unless-stopped'],
      ['on-failure',     'on-failure']
    ],
    netmode: [
      ['bridge', 'bridge'],
      ['host',   'host'],
      ['none',   'none']
    ],
    // A long-form port's protocol: — a bare word on its own line, unlike the
    // short form's slash-carrying value, so it is a genuine closed vocabulary
    // rather than something a dropdown's "nothing chosen" option has to undo.
    protocol: [
      ['tcp', 'tcp'],
      ['udp', 'udp']
    ],
    // The four B3 vocabularies below serve a long-form port or mount's
    // "more settings" extras — values taken from the compose specification,
    // not guessed, since these are otherwise unreachable in either view.
    portmode: [
      ['host',    'host'],
      ['ingress', 'ingress']
    ],
    volumetype: [
      ['bind',   'bind'],
      ['volume', 'volume'],
      ['tmpfs',  'tmpfs'],
      ['npipe',  'npipe'],
      ['cluster','cluster'],
      ['image',  'image']
    ],
    propagation: [
      ['rprivate', 'rprivate'],
      ['private',  'private'],
      ['rshared',  'rshared'],
      ['shared',   'shared'],
      ['rslave',   'rslave'],
      ['slave',    'slave']
    ],
    selinux: [
      ['z', 'z'],
      ['Z', 'Z']
    ],
    dependscondition: [
      ['service_started',                'wait until it has started'],
      ['service_healthy',                'wait until it reports healthy'],
      ['service_completed_successfully',  'wait until it has finished OK']
    ],
    pullpolicy: [
      ['always',        'always'],
      ['never',         'never'],
      ['missing',       'missing'],
      ['if_not_present', 'if_not_present'],
      ['refresh',       'refresh'],
      ['daily',         'daily'],
      ['weekly',        'weekly'],
      ['build',         'build']
    ],
    stopsignal: [
      ['SIGTERM', 'SIGTERM'],
      ['SIGINT',  'SIGINT'],
      ['SIGKILL', 'SIGKILL'],
      ['SIGHUP',  'SIGHUP'],
      ['SIGQUIT', 'SIGQUIT'],
      ['SIGUSR1', 'SIGUSR1'],
      ['SIGUSR2', 'SIGUSR2']
    ],
    ipc: [
      ['host',      'host'],
      ['none',      'none'],
      ['shareable', 'shareable']
    ],
    pid: [
      ['host', 'host']
    ],
    logdriver: [
      ['json-file', 'json-file'],
      ['local',     'local'],
      ['syslog',    'syslog'],
      ['journald',  'journald'],
      ['fluentd',   'fluentd'],
      ['none',      'none']
    ],
    networkdriver: [
      ['bridge',  'bridge'],
      ['host',    'host'],
      ['none',    'none'],
      ['macvlan', 'macvlan'],
      ['ipvlan',  'ipvlan'],
      ['overlay', 'overlay']
    ],
    volumedriver: [
      ['local', 'local']
    ],
    capability: [
      ['ALL',                'ALL'],
      ['CHOWN',              'CHOWN'],
      ['DAC_OVERRIDE',       'DAC_OVERRIDE'],
      ['DAC_READ_SEARCH',    'DAC_READ_SEARCH'],
      ['FOWNER',             'FOWNER'],
      ['FSETID',             'FSETID'],
      ['KILL',               'KILL'],
      ['SETGID',             'SETGID'],
      ['SETUID',             'SETUID'],
      ['SETPCAP',            'SETPCAP'],
      ['LINUX_IMMUTABLE',    'LINUX_IMMUTABLE'],
      ['NET_BIND_SERVICE',   'NET_BIND_SERVICE'],
      ['NET_BROADCAST',      'NET_BROADCAST'],
      ['NET_ADMIN',          'NET_ADMIN'],
      ['NET_RAW',            'NET_RAW'],
      ['IPC_LOCK',           'IPC_LOCK'],
      ['IPC_OWNER',          'IPC_OWNER'],
      ['SYS_MODULE',         'SYS_MODULE'],
      ['SYS_RAWIO',          'SYS_RAWIO'],
      ['SYS_CHROOT',         'SYS_CHROOT'],
      ['SYS_PTRACE',         'SYS_PTRACE'],
      ['SYS_PACCT',          'SYS_PACCT'],
      ['SYS_ADMIN',          'SYS_ADMIN'],
      ['SYS_BOOT',           'SYS_BOOT'],
      ['SYS_NICE',           'SYS_NICE'],
      ['SYS_RESOURCE',       'SYS_RESOURCE'],
      ['SYS_TIME',           'SYS_TIME'],
      ['SYS_TTY_CONFIG',     'SYS_TTY_CONFIG'],
      ['MKNOD',              'MKNOD'],
      ['LEASE',              'LEASE'],
      ['AUDIT_WRITE',        'AUDIT_WRITE'],
      ['AUDIT_CONTROL',      'AUDIT_CONTROL'],
      ['SETFCAP',            'SETFCAP'],
      ['MAC_OVERRIDE',       'MAC_OVERRIDE'],
      ['MAC_ADMIN',          'MAC_ADMIN'],
      ['SYSLOG',             'SYSLOG'],
      ['WAKE_ALARM',         'WAKE_ALARM'],
      ['BLOCK_SUSPEND',      'BLOCK_SUSPEND'],
      ['AUDIT_READ',         'AUDIT_READ'],
      ['PERFMON',            'PERFMON'],
      ['BPF',                'BPF'],
      ['CHECKPOINT_RESTORE', 'CHECKPOINT_RESTORE']
    ],
    // The generic true/false pair — matches BOOL_GENERIC.options in
    // tests/vocab-snapshot.js, not any one BOOL_CHOICES wording.
    boolean: [['true', 'true'], ['false', 'false']],

    // PLAN_15 phase 3: the survey's gap list. isolation, deploymode and
    // endpointmode are Windows-only or Docker-Swarm-only, which almost never
    // applies on an Unraid server — each value says so, rather than reading
    // as a plausible everyday choice.
    uts: [
      ['host', 'host']
    ],
    cgroup: [
      ['host',    'host'],
      ['private', 'private']
    ],
    usernsmode: [
      ['host', 'host']
    ],
    isolation: [
      ['default', 'default'],
      ['process', 'process'],
      ['hyperv',  'hyperv']
    ],
    deploymode: [
      ['replicated',     'replicated'],
      ['global',         'global'],
      ['replicated-job', 'replicated-job'],
      ['global-job',     'global-job']
    ],
    endpointmode: [
      ['vip',    'vip'],
      ['dnsrr',  'dnsrr']
    ],
    restartcondition: [
      ['none',       'none'],
      ['on-failure', 'on-failure'],
      ['any',        'any']
    ],
    updateorder: [
      ['start-first', 'start-first'],
      ['stop-first',  'stop-first']
    ],
    failureaction: [
      ['continue', 'continue'],
      ['rollback', 'rollback'],
      ['pause',    'pause']
    ],
    logmode: [
      ['blocking',     'blocking'],
      ['non-blocking', 'non-blocking']
    ],
    buildnetwork: [
      ['none',    'none'],
      ['host',    'host'],
      ['default', 'default']
    ]
  };

  // vocab(id) -> null | [[value, label], ...]
  //
  // Returns a fresh copy of the list every call, never the registry's own
  // array. stacks.js's netLoad() today does
  // CHOICES['setting/network_mode'].options.push(...) to append the
  // server's own docker networks — which permanently mutates a table every
  // service's dropdown shares (see the comment above serviceModeOptions()
  // in stacks.js for what that leak looks like from the far side). Handing
  // back a copy means a caller that repeats that mistake only ever grows its
  // own array.
  // hasOwnProperty, not a plain lookup, for the reason keyInfo() below uses
  // it too: 'constructor' and 'toString' are inherited from Object and would
  // come back as functions, so a bare check for truthiness reaches .slice()
  // on something that has none.
  function vocab(id) {
    if (!Object.prototype.hasOwnProperty.call(VOCAB, id)) return null;
    return VOCAB[id].slice();
  }

  // PLAN_15 phase 2: which vocabulary (a VOCAB id above) a key's VALUE is
  // drawn from, mirroring DESCRIPTIONS' "where" buckets for keys. Kept as a
  // separate table rather than folded into DESCRIPTIONS, because a key can
  // have help text with no fixed value list (image:) or a value list with no
  // help text worth adding twice — the two tables answer different questions.
  //
  // 'declared' is NOT one shared bucket the way DESCRIPTIONS.declared is. A
  // description of "driver" reads the same for a network or a volume, but the
  // LIST of drivers does not — bridge/host/macvlan means nothing for a
  // volume, and 'local' is the only volume driver this editor knows of. So
  // the four declaration kinds get their own entries here, keyed by kind
  // (path[0] for a declaration — 'networks', 'volumes', 'secrets', 'configs'),
  // and valueSuggestions() below resolves the kind before it ever looks here.
  var VOCAB_AT = {
    service: {
      restart: 'restart', network_mode: 'netmode', pull_policy: 'pullpolicy',
      stop_signal: 'stopsignal', ipc: 'ipc', pid: 'pid',
      cap_add: 'capability', cap_drop: 'capability',
      privileged: 'boolean', read_only: 'boolean', init: 'boolean',
      tty: 'boolean', stdin_open: 'boolean',
      // These six are reached through SERVICE_SPEC_KEYS, not KEYS — they have
      // no form control, so the editor gains a vocabulary with no change to
      // the form at all.
      uts: 'uts', cgroup: 'cgroup', userns_mode: 'usernsmode', isolation: 'isolation',
      attach: 'boolean', oom_kill_disable: 'boolean'
    },
    healthcheck: { disable: 'boolean' },
    logging: { driver: 'logdriver' },
    networks: { driver: 'networkdriver', internal: 'boolean', attachable: 'boolean', external: 'boolean',
                enable_ipv6: 'boolean' },
    volumes:  { driver: 'volumedriver', external: 'boolean' },
    secrets:  { external: 'boolean' },
    configs:  { external: 'boolean' },
    deploy:         { mode: 'deploymode', endpoint_mode: 'endpointmode' },
    restartpolicy:  { condition: 'restartcondition' },
    updateconfig:   { order: 'updateorder', failure_action: 'failureaction' },
    loggingoptions: { mode: 'logmode' },
    // A long-form dependency's own condition: — previously unreachable from
    // the editor, since suggestionContext() had no branch for it either.
    depends: { condition: 'dependscondition' },
    build: {
      network: 'buildnetwork', isolation: 'isolation',
      no_cache: 'boolean', pull: 'boolean', privileged: 'boolean'
    }
  };

  // Where a key's value (or list item) draws its NAMES from — the file's own
  // services, or one of its four declared namespaces, or every profile named
  // anywhere in it — alongside VOCAB_AT's fixed vocabularies above. Keyed the
  // same way: a `where` bucket, then the key itself. `prefix` is set only for
  // network_mode/ipc/pid, whose value is "service:<name>", not the bare name.
  //
  // Two things this needs no extra work for:
  //  - "service:" needs no "closed head, open tail" mechanism: the caret's
  //    word is whitespace-delimited, so the whole string "service:db"
  //    prefix-matches a typed "service:" and replaces the whole word on
  //    accept.
  //  - A volume's host half only suggests while the value is still a bare
  //    word — "- appd|" offers "appdata", but once "appdata:/config" is on
  //    the line the typed word ("appdata:/config") prefix-matches no
  //    declared name and the list goes quiet. That is correct, not a gap.
  var REF_AT = {
    service: {
      depends_on:   { from: 'services' },
      networks:     { from: 'networks' },
      secrets:      { from: 'secrets' },
      configs:      { from: 'configs' },
      profiles:     { from: 'profiles' },
      volumes:      { from: 'volumes' },
      network_mode: { from: 'services', prefix: 'service:' },
      ipc:          { from: 'services', prefix: 'service:' },
      pid:          { from: 'services', prefix: 'service:' }
    },
    build: { secrets: { from: 'secrets' } }
  };

  // refAtFor(key, where) -> null | a REF_AT entry — mirrors vocabIdFor()
  // just below, and is looked up the same way.
  function refAtFor(key, where) {
    var bucket = REF_AT[where];
    return bucket && Object.prototype.hasOwnProperty.call(bucket, key) ? bucket[key] : null;
  }

  // Turns a scanned name list into [value, label] pairs, through refNames()'s
  // one shared rule below — the same rule fromChoice()/serviceModeOptions()
  // in stacks.js apply to the form's own dropdowns. The label is the value,
  // prefix and all, and never a description of it: a dropdown has to show
  // what the compose file will say, or nothing connects the two.
  function refOptions(names, info, serviceName) {
    var list = refNames(names, info.from, serviceName), out = [];
    for (var i = 0; i < list.length; i++) {
      var val = info.prefix ? info.prefix + list[i] : list[i];
      out.push([val, val]);
    }
    return out;
  }

  // vocabIdFor(key, where, path) -> null | a VOCAB id
  //
  // hasOwnProperty for the same reason vocab()/keyInfo() use it: 'declared'
  // is resolved to the declaration's own kind (path[0]) first, since VOCAB_AT
  // has no 'declared' bucket of its own — see the comment above it.
  function vocabIdFor(key, where, path) {
    var bucket = where === 'declared' ? VOCAB_AT[path[0]] : VOCAB_AT[where];
    if (!bucket || !Object.prototype.hasOwnProperty.call(bucket, key)) return null;
    return bucket[key];
  }

  // One entry per key this editor knows how to describe, grouped by the
  // vocabulary it belongs to (a "where" — see keyInfo()). Titles match
  // KEYS/LEAVES/DECL_LEAVES exactly where one of those tables already names
  // the key, so the editor and the form never disagree about what to call
  // something.
  var DESCRIPTIONS = {
    top: {
      services: { title: 'Services', description: "The containers this compose file defines, each one written under its own name inside this block." },
      networks: { title: 'Networks', description: "Declares shared networks the services in this file can join, beyond the default network compose creates automatically." },
      volumes:  { title: 'Volumes', description: "Declares named volumes, storage areas Docker manages on the server's disk, so several containers can share the same data." },
      configs:  { title: 'Configs', description: "Declares configuration files services can read, kept separately from the file so they are easy to reuse or replace." },
      secrets:  { title: 'Secrets', description: "Declares sensitive files, such as passwords or keys, that services can read without writing them into the compose file itself." },
      name:     { title: 'Project name', description: "Sets the project name for this compose file, used as a prefix for the containers and networks it creates." },
      include:  { title: 'Include', description: "Pulls in another compose file's services as if they were written here." },
      version:  { title: 'Version', description: "The old compose file format version marker; modern compose ignores it, and it survives only for older tools that still expect one." }
    },

    service: {
      annotations:         { title: 'Annotations', description: "Adds metadata to the container in the same key: value form as labels, but on the lower-level object Docker or Kubernetes reads." },
      attach:              { title: 'Attach', description: "Controls whether this service's output is shown when running docker compose up; set to false to hide a noisy service's console output." },
      blkio_config:        { title: 'Disk I/O limits', description: "Limits how fast this container can read from and write to disk, using Linux's block I/O (input/output) controls." },
      build:               { title: 'Build', description: "Builds the image from a Dockerfile — a folder path, or a block of build settings. Set Image too to name what the build produces." },
      cap_add:             { title: 'Extra permissions', description: "Grants Linux capabilities the container would not normally have, such as NET_ADMIN for managing network interfaces." },
      cap_drop:            { title: 'Dropped permissions', description: "Removes Linux capabilities the container would otherwise have, tightening what it is allowed to do." },
      cgroup:              { title: 'Cgroup namespace', description: "Chooses whether the container gets its own cgroup, the Linux mechanism that limits CPU and memory, or shares its parent's." },
      cgroup_parent:       { title: 'Cgroup parent', description: "Puts the container's cgroup (its resource-limiting group) under a specific parent group instead of the default one." },
      command:             { title: 'Command', description: "Overrides the command the image normally runs when the container starts." },
      configs:             { title: 'Configs', description: "Lists the configs, declared under the top-level configs: section, this service can read as files inside the container." },
      container_name:      { title: 'Container name', description: "Sets the exact name Docker gives the container, instead of letting compose generate one." },
      cpu_count:           { title: 'CPU count', description: "The number of CPUs the container can use (Windows containers only)." },
      cpu_percent:         { title: 'CPU percent', description: "The percentage of a single CPU core the container can use (Windows containers only)." },
      cpu_period:          { title: 'CPU period', description: "The length, in microseconds, of the CPU scheduling window used to work out cpu_quota." },
      cpu_quota:           { title: 'CPU quota', description: "How much CPU time the container gets within each cpu_period, in microseconds." },
      cpu_rt_period:       { title: 'Real-time CPU period', description: "The real-time CPU scheduling period, in microseconds, for containers that need guaranteed low-latency CPU access." },
      cpu_rt_runtime:      { title: 'Real-time CPU runtime', description: "How much of each real-time period the container is guaranteed, in microseconds." },
      cpu_shares:          { title: 'CPU shares', description: "The container's relative share of CPU time compared with other containers when the CPU is under heavy demand." },
      cpus:                { title: 'CPU limit', description: "The maximum number of CPU cores the container can use, e.g. 1.5 for one and a half cores." },
      cpuset:              { title: 'CPU set', description: "Restricts the container to specific CPU cores, e.g. 0,1 for the first two." },
      credential_spec:     { title: 'Credential spec', description: "Points at the credential file a Windows container uses to join an Active Directory domain." },
      depends_on:          { title: 'Starts after', description: "Lists other services that must start, or finish healthily, before this one starts." },
      deploy:              { title: 'Resource limits', description: "Caps and reserves how much CPU and memory this container may use, plus restart and scaling settings mostly used by Docker Swarm." },
      develop:             { title: 'Develop (watch)', description: "Settings for docker compose watch, which rebuilds or syncs the container automatically when files change during development." },
      device_cgroup_rules: { title: 'Device cgroup rules', description: "Custom rules controlling which host devices the container is allowed to access." },
      devices:             { title: 'Devices', description: "Gives the container direct access to a host device, such as a USB stick or a graphics card." },
      dns:                 { title: 'DNS servers', description: "Custom DNS (Domain Name System, which turns names like example.com into addresses) servers this container uses instead of the host's own." },
      dns_opt:             { title: 'DNS options', description: "Extra options passed to the container's DNS resolver." },
      dns_search:          { title: 'DNS search domains', description: "Extra domain names appended when this container looks up a short hostname." },
      domainname:          { title: 'Domain name', description: "Sets the domain name reported inside the container, e.g. example.com." },
      entrypoint:          { title: 'Entrypoint', description: "Overrides the program the image runs first when the container starts, before any command is added to it." },
      env_file:            { title: 'Variable files', description: "Loads environment variables from a file instead of, or as well as, writing them one by one." },
      environment:         { title: 'Environment variables', description: "Sets environment variables inside the container, e.g. PUID=99." },
      expose:              { title: 'Internal ports', description: "Opens a port to other containers on the same network, without publishing it to the outside network." },
      extends:             { title: 'Extends', description: "Reuses settings from another service defined elsewhere, adding to or overriding them here." },
      external_links:      { title: 'External links', description: "Connects this container to another one that compose does not manage, by name." },
      extra_hosts:         { title: 'Extra hosts', description: "Adds extra entries to the container's hosts file, mapping a hostname to an IP address by hand." },
      gpus:                { title: 'GPUs', description: "Requests access to the server's graphics card (GPU) for this container, e.g. for hardware-accelerated video or AI workloads." },
      group_add:           { title: 'Extra groups', description: "Adds the container's user to extra Linux groups inside the container, on top of its own." },
      healthcheck:         { title: 'Health check', description: "How compose checks that the container is actually working, not just running." },
      hostname:            { title: 'Hostname', description: "Sets the hostname reported inside the container." },
      image:               { title: 'Image', description: "The container image to run, e.g. linuxserver/jellyfin:latest." },
      init:                { title: 'Init process', description: "Runs a minimal init process as PID 1 inside the container, which cleans up properly when the main program exits." },
      ipc:                 { title: 'IPC mode', description: "Controls whether this container shares memory (IPC, inter-process communication) with the host or another container." },
      isolation:           { title: 'Isolation', description: "The container isolation technology to use (Windows only, e.g. hyperv)." },
      label_file:          { title: 'Label files', description: "Loads labels from a file instead of writing them one by one." },
      labels:              { title: 'Labels', description: "Attaches metadata to the container as key: value pairs, e.g. for a tool like Traefik to read." },
      links:               { title: 'Links', description: "An older way of connecting this container to another one by name; networks: is preferred now." },
      logging:             { title: 'Logging', description: "How the container's console output is stored and rotated." },
      mac_address:         { title: 'MAC address', description: "Sets a fixed MAC (Media Access Control, a network hardware address) for the container's network interface." },
      mem_limit:           { title: 'Memory limit', description: "The most memory this container is allowed to use." },
      mem_reservation:     { title: 'Memory reservation', description: "A soft memory limit the container is guaranteed to get before mem_limit is enforced." },
      mem_swappiness:      { title: 'Memory swappiness', description: "How eagerly the container's memory is swapped to disk, from 0 (hardly ever) to 100 (aggressively)." },
      memswap_limit:       { title: 'Memory + swap limit', description: "The combined memory-plus-swap limit for the container." },
      network_mode:        { title: 'Network mode', description: "Chooses how this container connects to the network, e.g. host to share the server's own network directly." },
      networks:            { title: 'Networks', description: "Which networks, declared under the top-level networks: section, this container joins." },
      oom_kill_disable:    { title: 'Disable OOM kill', description: "Stops Linux from killing this container first when the server runs out of memory (OOM, out of memory)." },
      oom_score_adj:       { title: 'OOM score adjustment', description: "Adjusts how likely this container is to be killed first when the server runs out of memory." },
      pid:                 { title: 'Process namespace', description: "Shares the process namespace with the host or another container, letting one see the other's running processes." },
      pids_limit:          { title: 'Process limit', description: "The most processes, or threads, this container is allowed to run at once." },
      platform:            { title: 'Platform', description: "The CPU architecture and operating system to run this container as, e.g. linux/arm64." },
      ports:               { title: 'Published ports', description: "Makes a port inside the container reachable from your network, written as outside:inside — 8080:80 puts the container's port 80 on port 8080 of the server." },
      post_start:          { title: 'After start', description: "A command to run once, right after the container starts." },
      pre_stop:            { title: 'Before stop', description: "A command to run once, just before the container stops." },
      privileged:          { title: 'Privileged', description: "Gives the container full access to the host, bypassing most of Docker's normal safety limits." },
      // The warning is the important half (PLAN_69's own interim fix, which it
      // said should not wait for the rest of that plan): StaXX never passes
      // --profile, so a service tagged with one is simply skipped when the
      // stack starts. Compose is doing exactly as asked, so there is no error
      // and nothing on screen to explain it — which is why the field itself
      // has to say so.
      profiles:            { title: 'Profiles', description: "Marks this service as only starting when a matching profile is chosen, so one compose file can describe several optional setups. StaXX cannot choose a profile yet, so a service listed here will not start when you start this stack, and nothing will say why." },
      provider:            { title: 'Provider', description: "Runs this service through an external provider plugin instead of as a normal container." },
      pull_policy:         { title: 'When to pull the image', description: "When to fetch the image from its registry — always, never, or only if it is missing." },
      pull_refresh_after:  { title: 'Pull refresh', description: "How long a pulled image is trusted before compose checks its registry for a newer one again." },
      read_only:           { title: 'Read-only filesystem', description: "Makes the container's own filesystem read-only, so nothing inside it can write to disk except through mounted volumes." },
      restart:             { title: 'Restart policy', description: "What to do if the container stops — for example always restart it, or only restart it if it failed." },
      runtime:             { title: 'Runtime', description: "The container runtime to use, e.g. nvidia for GPU-enabled containers." },
      scale:               { title: 'Scale', description: "How many copies of this container to run at once." },
      secrets:             { title: 'Secrets', description: "Which secrets, declared under the top-level secrets: section, this service can read as files inside the container." },
      security_opt:        { title: 'Security options', description: "Fine-grained Linux security settings, such as which security profile (AppArmor or SELinux) applies to the container." },
      shm_size:            { title: 'Shared memory size', description: "The size of /dev/shm, a shared-memory folder some programs use for temporary data." },
      stdin_open:          { title: 'Keep input open', description: "Keeps the container's standard input open, as if it were run interactively." },
      stop_grace_period:   { title: 'Stop grace period', description: "How long to wait for the container to stop cleanly before forcing it to stop." },
      stop_signal:         { title: 'Stop signal', description: "The signal sent to ask the container to stop, e.g. SIGTERM." },
      storage_opt:         { title: 'Storage options', description: "Storage driver options for the container's own filesystem." },
      sysctls:             { title: 'Kernel settings', description: "Kernel (the core of the operating system) settings applied inside the container." },
      tmpfs:               { title: 'Temporary filesystem', description: "Mounts a temporary, memory-backed folder inside the container that disappears when it stops." },
      tty:                 { title: 'Terminal (tty)', description: "Gives the container a terminal, as if it were run interactively." },
      ulimits:             { title: 'Resource ulimits', description: "Resource limits Linux enforces on the container, such as the most files it can open at once." },
      user:                { title: 'User', description: "The username or user ID the container's process runs as, instead of the image's default." },
      userns_mode:         { title: 'User namespace', description: "Controls whether the container gets its own separate range of user IDs from the host." },
      uts:                 { title: 'UTS namespace', description: "Controls whether the container shares the host's UTS namespace — its hostname and domain name." },
      volumes:             { title: 'Volumes', description: "Mounts a folder or file from the server into the container, written as host:container — /mnt/user/media:/data shares that folder with the container." },
      volumes_from:        { title: 'Volumes from', description: "Mounts all the same volumes another container already has." },
      working_dir:         { title: 'Working folder', description: "The folder inside the container that commands run from by default." }
    },

    healthcheck: {
      test:           { title: 'The check itself', description: "The command Docker runs inside the container to decide whether it is healthy, e.g. checking that a web server answers." },
      interval:       { title: 'Check every', description: "How often the health check runs once the container is up, e.g. every 30 seconds." },
      timeout:        { title: 'Give up after', description: "How long a single check is allowed to take before it counts as a failure." },
      retries:        { title: 'Failures allowed', description: "How many failed checks in a row before the container is marked unhealthy." },
      start_period:   { title: 'Grace period at start', description: "How long a slow-starting container is given before failed checks start counting against it." },
      start_interval: { title: 'Checking every, while starting', description: "How often the check runs during that start-up grace period, which can be shorter than the normal interval." },
      disable:        { title: 'Disabled', description: "Switches the health check off entirely, even if the image itself defines one." },
      // The form splits test: into these two boxes (see readTest()/writeTest())
      // rather than showing compose's own CMD-SHELL spelling, so their help
      // talks about what each box does instead.
      // Titles are inferTitle()'s own two strings, not variations on them —
      // these describe the two boxes the form splits test: into, and a
      // description headed differently from the label above it reads as being
      // about something else.
      'test.mode':    { title: 'How the check runs', description: "Chooses how the check is carried out — running a command inside the container, or switching the check off." },
      'test.command': { title: 'The check itself', description: "The command the health check runs; it counts as healthy when this command exits without an error." }
    },

    // deploy:'s own direct children (from DEPLOY_LEAVES) come first, offered
    // while typing inside deploy: itself. The four dotted paths below sit
    // several levels deeper, at LEAVES.deploy's own paths — they exist for
    // the form's fields, which are built at those deeper paths directly.
    // Nearly everything here is a Docker Swarm concept and says so, since it
    // mostly does nothing on the single-host setup Unraid actually runs.
    deploy: {
      mode:            { title: 'Replication mode', description: "How this service is scheduled — a set number of copies, or one on every swarm node (Docker Swarm only)." },
      replicas:        { title: 'Number of copies', description: "How many copies of this service to run when mode is replicated (Docker Swarm only)." },
      labels:          { title: 'Deployment labels', description: "Metadata attached to the service itself, rather than to the containers it creates, as key: value pairs (Docker Swarm only)." },
      endpoint_mode:   { title: 'Endpoint mode', description: "How other services reach this one — one shared address, or a DNS record for each copy (Docker Swarm only)." },
      placement:       { title: 'Placement', description: "Which nodes in the swarm this service is allowed to run on (Docker Swarm only)." },
      resources:       { title: 'Resource limits', description: "Caps and reserves how much CPU and memory this container is allowed to use." },
      restart_policy:  { title: 'Restart policy (swarm)', description: "When and how often Docker Swarm restarts a failed task — separate from the restart: setting above, which this replaces under deploy: (Docker Swarm only)." },
      rollback_config: { title: 'Rollback settings', description: "How to roll a service back to its previous version if an update goes wrong (Docker Swarm only)." },
      update_config:   { title: 'Update settings', description: "How a rolling update is carried out — how many copies at once, and what to do if one fails (Docker Swarm only)." },
      'resources.limits.cpus':         { title: 'CPU limit', description: "The most CPU this container may use — a hard cap it is never allowed to cross." },
      'resources.limits.memory':       { title: 'Memory limit', description: "The most memory this container may use — a hard cap it is never allowed to cross." },
      'resources.reservations.cpus':   { title: 'CPU reserved', description: "The CPU this container is guaranteed to get, set aside for it even when the server is busy." },
      'resources.reservations.memory': { title: 'Memory reserved', description: "The memory this container is guaranteed to get, set aside for it even when the server is busy." }
    },

    // deploy.restart_policy's own settings — a Docker Swarm concept distinct
    // from the service-level restart: policy above, which is why it needs
    // its own bucket rather than sharing 'deploy'.
    restartpolicy: {
      condition:    { title: 'Restart condition', description: "Which outcomes should trigger a restart — any exit, none, or only a failure (Docker Swarm only)." },
      delay:        { title: 'Restart delay', description: "How long to wait before restarting a failed task (Docker Swarm only)." },
      max_attempts: { title: 'Restart attempts', description: "How many times to retry restarting before giving up (Docker Swarm only)." },
      window:       { title: 'Restart window', description: "How long to wait before deciding whether a restart succeeded (Docker Swarm only)." }
    },

    // deploy.update_config and deploy.rollback_config share this bucket —
    // identical settings, for a rolling update and for undoing one.
    updateconfig: {
      parallelism:       { title: 'Update parallelism', description: "How many copies to update at once during a rolling update (Docker Swarm only)." },
      delay:             { title: 'Update delay', description: "How long to wait between updating each batch of copies (Docker Swarm only)." },
      failure_action:    { title: 'On update failure', description: "What to do if updating a copy fails — carry on, roll back, or pause (Docker Swarm only)." },
      monitor:           { title: 'Failure monitoring window', description: "How long to watch a newly updated copy for failure before moving on (Docker Swarm only)." },
      max_failure_ratio: { title: 'Failure tolerance', description: "The share of updated copies allowed to fail before the whole update is considered failed (Docker Swarm only)." },
      order:             { title: 'Update order', description: "Whether the new copy starts before the old one stops, or the old one stops first (Docker Swarm only)." }
    },

    logging: {
      driver: { title: 'Log driver', description: "Which logging driver stores the container's console output, e.g. json-file (the default) or a remote logging service." }
    },

    // logging.options is a free-form map — any option a driver understands
    // is legal — so this bucket describes the common ones as a hint, not a
    // complete list.
    loggingoptions: {
      mode:      { title: 'Blocking mode', description: "Whether the container waits for the log driver to keep up, or carries on and risks dropping log lines." },
      'max-size': { title: 'Max log file size', description: "The largest a single log file is allowed to grow before it is rotated." },
      'max-file': { title: 'Log files kept', description: "How many rotated log files to keep before the oldest is deleted." },
      tag:       { title: 'Log tag', description: "A custom tag added to each log line, useful for telling one container's logs apart from another's." },
      labels:    { title: 'Labels in logs', description: "Which of this container's labels to include alongside its log output." },
      env:       { title: 'Environment in logs', description: "Which of this container's environment variables to include alongside its log output." }
    },

    build: {
      context:             { title: 'Build context', description: "Where to find the files, a folder path or a Git URL, used to build the image." },
      dockerfile:          { title: 'Dockerfile path', description: "The name of the Dockerfile to use, when it is not simply called Dockerfile." },
      args:                { title: 'Build arguments', description: "Build-time variables passed into the Dockerfile, e.g. a version number baked into the image." },
      target:              { title: 'Build stage', description: "Builds only up to a named stage in a multi-stage Dockerfile, instead of the whole thing." },
      cache_from:          { title: 'Cache sources', description: "Extra image sources to reuse layers from, speeding up the build." },
      cache_to:            { title: 'Cache export', description: "Where to export this build's layers so a later build can reuse them." },
      network:             { title: 'Build network', description: "Which network the build process itself can use, e.g. to reach a private package server." },
      platforms:           { title: 'Platforms', description: "The CPU architectures this image can be built for, e.g. linux/amd64 and linux/arm64." },
      shm_size:            { title: 'Shared memory size', description: "The size of /dev/shm made available to the build process itself." },
      privileged:          { title: 'Privileged build', description: "Runs the build process with full access to the host, bypassing Docker's normal safety limits." },
      pull:                { title: 'Always pull base images', description: "Always fetches the latest version of any base image before building, rather than reusing a cached copy." },
      labels:              { title: 'Image labels', description: "Attaches metadata to the built image as key: value pairs." },
      secrets:             { title: 'Build secrets', description: "Makes secrets, declared under the top-level secrets: section, available to the build process without baking them into the image." },
      ssh:                 { title: 'SSH access', description: "Passes an SSH (Secure Shell, used to authenticate with private Git servers) key or agent into the build, for pulling private dependencies." },
      additional_contexts: { title: 'Extra build contexts', description: "Extra named sources of files the Dockerfile can pull from, alongside the main build context." },
      no_cache:            { title: 'Ignore build cache', description: "Rebuilds from scratch, ignoring any cached layers from a previous build." },
      isolation:           { title: 'Isolation', description: "The container isolation technology used while building (Windows only, e.g. hyperv)." },
      extra_hosts:         { title: 'Extra hosts', description: "Adds extra entries to the build process's hosts file, mapping a hostname to an IP address by hand." },
      tags:                { title: 'Extra image tags', description: "Extra names (tags) to give the built image, besides the one from image:." },
      ulimits:             { title: 'Build ulimits', description: "Resource limits enforced on the build process itself, such as the most files it can open at once." }
    },

    // One shared bucket for all four declaration kinds (networks, volumes,
    // secrets, configs) — a network's driver and a volume's driver mean the
    // same thing, so there is no reason to describe them twice. Titles reused
    // exactly from DECL_LEAVES, except networkRow/volumeRow: those two are
    // not compose keys at all but the whole row, whose one box answers
    // "already exists, or created here" rather than naming a driver, so
    // driver's own text no longer describes what the reader is looking at.
    declared: {
      driver:      { title: 'Driver', description: "Which plugin manages this network or volume — the default is fine for almost everyone, and only needs changing for a specialised storage or networking setup." },
      networkRow:  { title: 'Network', description: "This network, by name. Set the box beside it to external if the network already exists on the server and this file only joins it, to a driver name if compose should create it a particular way, or leave it blank for compose to create an ordinary network with that name." },
      volumeRow:   { title: 'Volume', description: "This volume, by name. Set the box beside it to external if the volume already exists on the server and this file only uses it, to a driver name if compose should create it a particular way, or leave it blank for compose to create an ordinary volume with that name." },
      internal:    { title: 'Internal only, no outside access', description: "Cuts this network off from the outside world, so containers on it can only talk to each other, not the internet." },
      external:    { title: 'Created outside this file', description: "Tells compose this network, volume, secret or config already exists, rather than asking it to create one." },
      name:        { title: 'Real name in Docker', description: "The real name this network or volume has in Docker, if it should differ from the name used inside this file." },
      attachable:  { title: 'Attachable', description: "Lets standalone containers, ones not managed by this compose file, join this network as well." },
      file:        { title: 'File on the server', description: "The path on the server to the file this secret or config reads its contents from." },
      environment: { title: 'From a variable', description: "Reads this secret's value from an environment variable instead of a file." },
      driver_opts: { title: 'Driver options', description: "Extra settings passed straight to the network or volume driver, specific to whichever one is in use." },
      enable_ipv6: { title: 'IPv6', description: "Turns on IPv6 addressing for this network, alongside the usual IPv4." },
      ipam:        { title: 'IP address management', description: "Controls how addresses are handed out on this network, such as a specific subnet, instead of leaving it to Docker." },
      labels:      { title: 'Labels', description: "Attaches metadata to this network or volume as key: value pairs." }
    },

    // depends_on's long form: a dependency's OWN settings (its condition,
    // and the two folded ones below it), not the service keys of the same
    // name — a dependency's 'restart' has nothing to do with the service-level
    // restart: policy above.
    depends: {
      condition: { title: 'When the dependency counts as ready', description: "What counts as ready before this service starts — the dependency simply running, or reporting healthy, or having finished." },
      restart:   { title: 'Restart this service too when the dependency restarts', description: "Restarts this service automatically whenever the dependency it relies on restarts." },
      required:  { title: 'This dependency must start successfully for this service to start', description: "Switch this off to let this service start even if the dependency fails — otherwise a failed dependency stops this service starting too." }
    }
  };

  /**
   * keyInfo(key, where) -> null | { title, description }
   *
   * `where` is one of 'top', 'service', 'healthcheck', 'deploy', 'logging',
   * 'build', 'declared' — the vocabulary the key is being read against, since
   * the same word can mean different things in different ones ('driver'
   * under logging is a log driver; under a network it is a network driver).
   */
  function keyInfo(key, where) {
    var table = DESCRIPTIONS[where];
    var entry = table && Object.prototype.hasOwnProperty.call(table, key) ? table[key] : null;
    return entry ? { title: entry.title, description: entry.description } : null;
  }

  // A dotted setting target such as 'deploy.mode' names a leaf several levels
  // under one of these four blocks; splits it into the DESCRIPTIONS bucket
  // ('deploy') and the key inside it ('mode'). Shared by fieldHelp() below
  // and inferTitle()'s dotted-target fallback, so there is exactly one place
  // that knows the four bucket names.
  function dottedBucket(target) {
    var m = /^(healthcheck|deploy|logging|build)\.(.+)$/.exec(target);
    return m ? { where: m[1], key: m[2] } : null;
  }

  /**
   * fieldHelp(field) -> null | { title, description }
   *
   * Maps one field the Form pane rendered (see buildForm()) back to its
   * DESCRIPTIONS entry. Never throws — a missing or malformed field is null,
   * the same answer as "nothing to say here", which is also the honest
   * answer for a field the Advanced catch-all built from a key the file
   * actually has but this editor does not otherwise recognise (a
   * misspelling such as portz:).
   */
  function fieldHelp(field) {
    try {
      if (!field) return null;
      var target = field.target;

      if (field.binder === 'setting') {
        if (typeof target !== 'string') return null;
        var db = dottedBucket(target);
        return db ? keyInfo(db.key, db.where) : keyInfo(target, 'service');
      }

      if (field.binder === 'declared') {
        // A fold row is one named setting; its LAST dotted segment is that
        // setting's key. A non-fold row's box holds the declaration's own
        // primary setting instead — its target is just "<kind>.<name>", and
        // a name can itself contain dots (a network called "br0.2"), so the
        // last segment there is part of the name, not a setting.
        if (field.fold) {
          var dsegs = String(target).split('.');
          return keyInfo(dsegs[dsegs.length - 1], 'declared');
        }
        if (field.declKind === 'networks') return keyInfo('networkRow', 'declared');
        if (field.declKind === 'volumes') return keyInfo('volumeRow', 'declared');
        var primary = DECL_PRIMARY[field.declKind];
        return primary ? keyInfo(primary, 'declared') : null;
      }

      if (field.binder === 'depends') {
        if (field.fold) {
          var fsegs = String(target).split('.');
          return keyInfo(fsegs[fsegs.length - 1], 'depends');
        }
        return keyInfo('condition', 'depends');
      }

      // Ports, volumes, variables, labels, devices and other list entries
      // get their help from the group heading, not per row.
      return null;
    } catch (e) {
      return null;
    }
  }

  // Every key one of this file's own tables names but DESCRIPTIONS cannot
  // describe — the guard that stops a key being added to KEYS/LEAVES/
  // DECL_LEAVES/DEPENDS_LEAVES without anyone writing its help sentence.
  // Exists only so a test can demand it comes back empty.
  function helpGaps() {
    var gaps = [];
    function check(key, where) { if (!keyInfo(key, where)) gaps.push({ key: key, where: where }); }

    for (var k in KEYS) { if (KEYS.hasOwnProperty(k)) check(k, 'service'); }
    for (var hk in LEAVES.healthcheck) { if (LEAVES.healthcheck.hasOwnProperty(hk)) check(hk, 'healthcheck'); }
    for (var lk in LEAVES.logging) { if (LEAVES.logging.hasOwnProperty(lk)) check(lk, 'logging'); }
    for (var dk in LEAVES.deploy) { if (LEAVES.deploy.hasOwnProperty(dk)) check(dk, 'deploy'); }
    for (var dlk in DEPLOY_LEAVES) { if (DEPLOY_LEAVES.hasOwnProperty(dlk)) check(dlk, 'deploy'); }
    for (var bk in BUILD_LEAVES) { if (BUILD_LEAVES.hasOwnProperty(bk)) check(bk, 'build'); }
    for (var kind in DECL_LEAVES) {
      if (!DECL_LEAVES.hasOwnProperty(kind)) continue;
      for (var ck in DECL_LEAVES[kind]) { if (DECL_LEAVES[kind].hasOwnProperty(ck)) check(ck, 'declared'); }
    }
    for (var kind2 in DECL_SPEC_KEYS) {
      if (!DECL_SPEC_KEYS.hasOwnProperty(kind2)) continue;
      var specKeys = DECL_SPEC_KEYS[kind2];
      for (var si = 0; si < specKeys.length; si++) check(specKeys[si], 'declared');
    }
    for (var pk in DEPENDS_LEAVES) { if (DEPENDS_LEAVES.hasOwnProperty(pk)) check(pk, 'depends'); }
    check('condition', 'depends');

    for (var ri = 0; ri < RESTART_POLICY_KEYS.length; ri++) check(RESTART_POLICY_KEYS[ri], 'restartpolicy');
    for (var ui = 0; ui < UPDATE_CONFIG_KEYS.length; ui++) check(UPDATE_CONFIG_KEYS[ui], 'updateconfig');
    for (var oi = 0; oi < LOGGING_OPTIONS_KEYS.length; oi++) check(LOGGING_OPTIONS_KEYS[oi], 'loggingoptions');

    return gaps;
  }

  // LEAVES/BUILD_LEAVES paths are dotted (deploy's are several levels below
  // deploy: itself), but the suggestion caret only ever sits at a DIRECT
  // child, so only the first segment of each path is ever offered.
  function leafTopKeys(table) {
    var seen = {}, out = [];
    for (var k in table) {
      if (!table.hasOwnProperty(k)) continue;
      var top = k.split('.')[0];
      if (!seen[top]) { seen[top] = true; out.push(top); }
    }
    return out;
  }

  // Matches a key's ancestry (a top-down array of key names, root first) to
  // one of the positions this editor understands, returning the keys it
  // offers there and which DESCRIPTIONS bucket describes them — or null for
  // anywhere else, including directly under 'services' (a name the user
  // invents, not a key this editor knows).
  //
  // `scan` is optional and carries fileNames()'s result — needed for exactly
  // one position, a long-form dependency's own key, since that key IS
  // another service's name and has no fixed vocabulary to offer instead.
  // keySuggestions() only computes it once this shape is already confirmed,
  // so an ordinary caret position never pays for a scan it does not need;
  // describeKeyAt() never passes one, so that path keeps returning null,
  // unchanged from before.
  function suggestionContext(path, scan) {
    if (path.length === 0) return { keys: TOP_SPEC_KEYS, where: 'top' };

    if (path[0] === 'services') {
      if (path.length === 2) return { keys: SERVICE_SPEC_KEYS, where: 'service' };
      if (path.length === 3) {
        var w = path[2];
        if (w === 'healthcheck' || w === 'logging') return { keys: leafTopKeys(LEAVES[w]), where: w };
        if (w === 'deploy') return { keys: leafTopKeys(DEPLOY_LEAVES), where: 'deploy' };
        if (w === 'build') return { keys: leafTopKeys(BUILD_LEAVES), where: 'build' };
        if (w === 'depends_on' && scan) {
          return { keys: refNames(scan.services, 'services', path[1]), where: 'services' };
        }
      }
      // Two levels deeper than the block above: deploy's own sub-blocks,
      // logging's free-form options map (a hint, not a closed list — see the
      // comment above LOGGING_OPTIONS_KEYS), and a long-form dependency's own
      // settings (condition/restart/required) — a closed set, so no scan is
      // needed here even though the block above it needed one.
      if (path.length === 4) {
        if (path[2] === 'deploy' && path[3] === 'restart_policy') {
          return { keys: RESTART_POLICY_KEYS, where: 'restartpolicy' };
        }
        if (path[2] === 'deploy' && (path[3] === 'update_config' || path[3] === 'rollback_config')) {
          return { keys: UPDATE_CONFIG_KEYS, where: 'updateconfig' };
        }
        if (path[2] === 'logging' && path[3] === 'options') {
          return { keys: LOGGING_OPTIONS_KEYS, where: 'loggingoptions' };
        }
        if (path[2] === 'depends_on') {
          return { keys: DEPENDS_KEYS, where: 'depends' };
        }
      }
      return null;
    }

    if (path.length === 2 && DECL_SPEC_KEYS[path[0]]) {
      return { keys: DECL_SPEC_KEYS[path[0]], where: 'declared' };
    }
    return null;
  }

  function classifyAll(lines) {
    var cls = [];
    for (var i = 0; i < lines.length; i++) cls.push(classify(lines[i], i));
    return cls;
  }

  // From the caret's own indent, walks up to the nearest line above with a
  // smaller indent, records it if it is a key, and repeats — rebuilding the
  // path from the root without ever needing a parsed tree. Returns null the
  // moment a smaller indent turns up that is NOT a key: something the walk
  // cannot make sense of, so neither can the caller.
  function keyPathAbove(cls, lineIdx, indent) {
    var path = [], curIndent = indent, i = lineIdx - 1;
    while (i >= 0 && curIndent > 0) {
      var c = cls[i];
      if (c.kind === 'blank' || c.kind === 'comment') { i--; continue; }
      if (c.indent >= curIndent) { i--; continue; }        // a sibling, or a sibling's child
      if (c.kind !== 'key') return null;
      path.unshift(c.key);
      curIndent = c.indent;
      i--;
    }
    return path;
  }

  // The keys already written in the same block, at the same indent as the
  // caret's own line — offering one of these again would offer a mapping key
  // that already exists. The caret's own line is excluded, so retyping an
  // existing key's own name never suggests that name is somehow taken.
  function siblingKeysOf(cls, lineIdx, indent) {
    var keys = {}, i, c;
    for (i = lineIdx - 1; i >= 0; i--) {
      c = cls[i];
      if (c.kind === 'blank' || c.kind === 'comment') continue;
      if (c.indent < indent) break;
      if (c.indent === indent && c.kind === 'key') keys[c.key] = true;
    }
    for (i = lineIdx + 1; i < cls.length; i++) {
      c = cls[i];
      if (c.kind === 'blank' || c.kind === 'comment') continue;
      if (c.indent < indent) break;
      if (c.indent === indent && c.kind === 'key') keys[c.key] = true;
    }
    return keys;
  }

  // Is `col` sitting in the key position of this line — after the leading
  // spaces, before any ':' on it? Returns the partial word's bounds and the
  // line's indent, or null. A line with no colon at all is read as a key
  // with nothing typed after it yet, which is what "before any :" means when
  // there is none.
  function keyPositionOnLine(line, c, col) {
    if (c.kind === 'comment' || c.kind === 'seq') return null;

    var indent = c.indent, limit;
    if (c.kind === 'key') {
      limit = indent + c.keyRaw.length;                     // the colon sits right here
    } else if (c.kind === 'blank' || c.kind === 'other') {
      if (line.slice(indent).indexOf(':') >= 0) return null; // a colon we could not read as a key line
      limit = line.length;
    } else {
      return null;
    }
    if (col < indent || col > limit) return null;

    var s = col;
    while (s > indent && line.charAt(s - 1) !== ' ' && line.charAt(s - 1) !== '\t') s--;
    var e = col;
    while (e < limit && line.charAt(e) !== ' ' && line.charAt(e) !== '\t') e++;

    return { indent: indent, start: s, end: e, prefix: line.slice(s, e) };
  }

  // Orders and filters the vocabulary for one position: prefix matches
  // first, then the rest that merely contain it, alphabetical within each
  // group, and never a key the block already has.
  function suggestionList(keys, where, prefix, exclude) {
    var pl = prefix.toLowerCase(), starts = [], contains = [];
    for (var i = 0; i < keys.length; i++) {
      var k = keys[i];
      if (exclude[k]) continue;
      var info = keyInfo(k, where);
      var entry = { key: k, title: info ? info.title : k };
      var at = k.toLowerCase().indexOf(pl);
      if (at === 0) starts.push(entry); else if (at > 0) contains.push(entry);
    }
    function byKey(a, b) { return a.key < b.key ? -1 : a.key > b.key ? 1 : 0; }
    starts.sort(byKey);
    contains.sort(byKey);
    return starts.concat(contains);
  }

  /**
   * keySuggestions(text, offset) -> null | { start, end, prefix, keys }
   *
   * `offset` is a character offset into `text` (the caret). Works from the
   * raw text alone — see the section comment above for why parse() is never
   * called here. Never throws: malformed input comes back as null, the same
   * answer as "nothing to suggest here".
   */
  function keySuggestions(text, offset) {
    try {
      text = String(text == null ? '' : text);
      if (typeof offset !== 'number' || isNaN(offset) || offset < 0) return null;

      var lines = text.split('\n');
      var cls = classifyAll(lines);

      var starts = [], off = 0, i;
      for (i = 0; i < lines.length; i++) { starts.push(off); off += lines[i].length + 1; }
      var lineIdx = lineAtOffset({ lineStart: starts }, offset);
      var lineStartOff = starts[lineIdx];
      var col = offset - lineStartOff;

      var pos = keyPositionOnLine(lines[lineIdx], cls[lineIdx], col);
      if (!pos) return null;

      var path = keyPathAbove(cls, lineIdx, pos.indent);
      if (!path) return null;
      var ctx = suggestionContext(path);
      // A long-form dependency's own key is another service's name, not a
      // fixed vocabulary — the one shape that needs a scan, and only once
      // the shape itself is already confirmed, so the scan stays lazy.
      if (!ctx && path.length === 3 && path[0] === 'services' && path[2] === 'depends_on') {
        ctx = suggestionContext(path, fileNames(text));
      }
      if (!ctx) return null;

      var exclude = siblingKeysOf(cls, lineIdx, pos.indent);
      var keys = suggestionList(ctx.keys, ctx.where, pos.prefix, exclude);

      return { start: lineStartOff + pos.start, end: lineStartOff + pos.end, prefix: pos.prefix, keys: keys };
    } catch (e) {
      return null;
    }
  }

  // The value's own span on a line, from `start` (already sitting on the
  // first non-space character — just past "key: " or just past "- ") to
  // wherever a trailing comment begins. Mirrors splitComment(), but a '#'
  // sitting AT `start` itself ("key: # note", "- # note") is still a comment
  // even though nothing in the sliced text says so — the space that made it
  // one is the space already skipped to reach `start`, so splitComment()
  // never gets to see it. Caught here instead, once, rather than at both
  // call sites below.
  function valueRegion(line, start) {
    if (start < line.length && line.charAt(start) === '#') return { start: start, end: start };
    var split = splitComment(line.slice(start));
    return { start: start, end: start + split.value.length };
  }

  // Is the caret sitting inside an unterminated ${...} in `text` (the value
  // up to the caret)? Any compose value may be written ${VAR} or
  // ${VAR:-default}, and popping a list of restart policies over someone
  // typing a variable name is the feature getting in the way rather than
  // helping.
  function caretInInterpolation(text) {
    var open = text.lastIndexOf('${');
    return open >= 0 && text.indexOf('}', open) < 0;
  }

  // Orders and filters a vocabulary's [value, label] pairs for one caret
  // position: prefix matches first, then values that merely contain the
  // typed text — but, unlike suggestionList() above, NEVER re-sorted within
  // a group. restart's four values and stop_signal's seven are in a
  // deliberate order (commonest and safest first), the same order the form's
  // dropdowns show them in, and alphabetising here would leave the editor
  // and the form disagreeing about the order of the same list.
  function vocabSuggestionList(list, prefix) {
    var pl = prefix.toLowerCase(), starts = [], contains = [];
    for (var i = 0; i < list.length; i++) {
      var val = list[i][0], label = list[i][1];
      var at = val.toLowerCase().indexOf(pl);
      var entry = { key: val, title: label };
      if (at === 0) starts.push(entry); else if (at > 0) contains.push(entry);
    }
    return starts.concat(contains);
  }

  /**
   * valueSuggestions(text, offset) -> null | { start, end, prefix, keys, value: true }
   *
   * The mirror image of keySuggestions() above, for the value half of a
   * key: value line, or an item in a `- ` list whose parent key carries a
   * vocabulary (cap_add, cap_drop, ...). Returns the exact same shape
   * keySuggestions() does, so the suggestion panel, its keyboard handling,
   * positioning and clipping all work unchanged — `value: true` is the only
   * addition, there only so the caller knows not to append ': ' on accept
   * the way it does for a key.
   *
   * Never calls parse(), for the reason given in the section comment above.
   * Never throws: malformed input comes back as null.
   */
  function valueSuggestions(text, offset) {
    try {
      text = String(text == null ? '' : text);
      if (typeof offset !== 'number' || isNaN(offset) || offset < 0) return null;

      var lines = text.split('\n');
      var cls = classifyAll(lines);

      var starts = [], off = 0, i;
      for (i = 0; i < lines.length; i++) { starts.push(off); off += lines[i].length + 1; }
      var lineIdx = lineAtOffset({ lineStart: starts }, offset);
      var lineStartOff = starts[lineIdx];
      var col = offset - lineStartOff;
      var line = lines[lineIdx];
      var c = cls[lineIdx];

      var region, path, key;

      if (c.kind === 'key') {
        // The colon sits right after the key (see keyPositionOnLine's own
        // comment on the same arithmetic). YAML needs a space after it, so
        // "restart:|" with no space is not a value position at all — typing
        // there would write "restart:always", a plain scalar string, not a
        // key: value pair.
        var colonPos = c.indent + c.keyRaw.length;
        if (line.charAt(colonPos + 1) !== ' ' && line.charAt(colonPos + 1) !== '\t') return null;
        var vs = colonPos + 1;
        while (vs < line.length && (line.charAt(vs) === ' ' || line.charAt(vs) === '\t')) vs++;

        region = valueRegion(line, vs);
        if (col < region.start || col > region.end) return null;

        path = keyPathAbove(cls, lineIdx, c.indent);
        if (!path) return null;
        key = c.key;
      } else if (c.kind === 'seq') {
        // A long form's own keys ("- target: 8080") are not the parent
        // list's values — out of scope for this phase.
        if (c.sub && c.sub.kind === 'key') return null;

        region = valueRegion(line, c.contentCol);
        if (col < region.start || col > region.end) return null;

        // keyPathAbove() walked from the item's own indent ends WITH the key
        // whose list this item belongs to (cap_add, say) — the containing
        // context is that path with the key itself lopped off the end.
        var fullPath = keyPathAbove(cls, lineIdx, c.indent);
        if (!fullPath || fullPath.length === 0) return null;
        key = fullPath[fullPath.length - 1];
        path = fullPath.slice(0, -1);
      } else {
        return null;
      }

      if (caretInInterpolation(line.slice(region.start, col))) return null;

      var ctx = suggestionContext(path);
      if (!ctx) return null;

      // Resolved ALONGSIDE the static vocabulary lookup, not after it: a key
      // with no VOCAB_AT entry (depends_on, service networks/secrets/...)
      // would otherwise hit the old "return null" below before this ever
      // ran. Static vocabulary first, then names, matching choiceFor()'s own
      // order in the form. The scan itself only runs once a position that
      // actually wants names has been confirmed (REF_AT has an entry) — see
      // the section comment above hostPaths() for why this never parse()s.
      var vocabId = vocabIdFor(key, ctx.where, path);
      var list = vocabId ? vocab(vocabId) : null;
      var refInfo = refAtFor(key, ctx.where);
      if (refInfo) {
        var scanned = fileNames(text)[refInfo.from];
        list = (list || []).concat(refOptions(scanned, refInfo, path[1]));
      }
      if (!list) return null;

      // The whitespace-delimited word under the caret, bounded to the
      // value's own span — the same widening keyPositionOnLine() does for a
      // key, just bounded by the value's start/end instead of the line's.
      var s = col; while (s > region.start && line.charAt(s - 1) !== ' ' && line.charAt(s - 1) !== '\t') s--;
      var e = col; while (e < region.end && line.charAt(e) !== ' ' && line.charAt(e) !== '\t') e++;
      var prefix = line.slice(s, e);

      var matches = vocabSuggestionList(list, prefix);
      // A single match identical to what is already typed is the thing
      // already written, popping back up over the next line — not a
      // suggestion.
      if (matches.length === 1 && matches[0].key.toLowerCase() === prefix.toLowerCase()) return null;

      return { start: lineStartOff + s, end: lineStartOff + e, prefix: prefix, keys: matches, value: true };
    } catch (e) {
      return null;
    }
  }

  /**
   * describeKeyAt(text, line, col) -> null | { key, title, description }
   *
   * `line` and `col` are 0-based. Exported as API.keyAt (see Exports below);
   * named differently in here because the parser already has its own
   * internal keyAt(ctx, i, col, allowSub) with a different job.
   */
  function describeKeyAt(text, line, col) {
    try {
      text = String(text == null ? '' : text);
      var lines = text.split('\n');
      if (line < 0 || line >= lines.length) return null;

      var cls = classifyAll(lines);
      var c = cls[line];
      if (c.kind !== 'key' || col < c.indent || col >= c.indent + c.keyRaw.length) return null;

      var path = keyPathAbove(cls, line, c.indent);
      if (!path) return null;
      var ctx = suggestionContext(path);
      if (!ctx) return null;

      var info = keyInfo(c.key, ctx.where);
      return info ? { key: c.key, title: info.title, description: info.description } : null;
    } catch (e) {
      return null;
    }
  }

  /* =====================================================================
   * Host paths
   *
   * API.hostPaths — every host-side path of a volume mount, for a check
   * that the folder actually exists on the server. Works from classify()
   * alone, the same way highlight() and keySuggestions() above do: this has
   * to run on a file mid-edit, which is exactly when parse() has the least
   * to say. A stack of the mapping keys enclosing the current line rebuilds
   * "services -> <name> -> volumes" without ever building a tree, so a
   * top-level volumes: block (named-volume DECLARATIONS, not mounts) never
   * reaches this — its entries are mapping keys, not sequence items, and
   * are never even looked at.
   * ===================================================================== */

  // The text of a scalar starting at `col` on `line`, quote-stripped, plus
  // where that text starts and how long it is IN THE SOURCE — so a caller
  // can box exactly what is on screen even though the reported value has
  // had its quotes removed. Returns null for anything scanValue() would
  // also seal (an unterminated quote, an escape whose offsets would no
  // longer line up with the raw text): one unreadable entry is skipped,
  // not the whole file.
  function scanEntryText(line, col) {
    var head = line.charAt(col);
    if (head === '"' || head === "'") {
      var end = quotedEnd(line, col);
      if (end < 0) return null;
      var inner = line.slice(col + 1, end);
      if (head === '"' && inner.indexOf('\\') >= 0) return null;
      if (head === "'" && inner.indexOf("''") >= 0) return null;
      return { text: inner, col: col + 1 };
    }
    var split = splitComment(line.slice(col));
    return { text: split.value, col: col };
  }

  // Absolute (/mnt/...) or relative (./data) — the two shapes that resolve
  // to a real folder. Anything else — a bare name (appdata), a ${...} or
  // bare $VAR reference compose only fills in at run time — is either a
  // named volume or unresolvable, and neither is a path this can go and
  // check. A bare $VAR was being sent to the server exactly as written,
  // which could only ever come back "missing".
  function isHostPathLike(s) {
    if (s.indexOf('$') >= 0) return false;
    return s.charAt(0) === '/' || s.charAt(0) === '.';
  }

  // Reads one long-form volume item ({type:, source:, target:, ...}) that
  // starts at line i, whose dash-line classification is c (c.sub is the
  // mapping key beside the dash). Walks past every field at a deeper indent
  // so type: is seen even when it follows source: in the file, and returns
  // the index of the line after the item so the caller can skip straight
  // past it. Shared by hostPaths() and fileRefs(), which both need this and
  // nothing more from a long-form entry.
  function readVolumeItem(lines, i, c) {
    var itemIndent = c.indent, type = null, source = null, j = i;
    while (j < lines.length) {
      var cj = j === i ? c.sub : classify(lines[j], j);
      if (cj.kind === 'blank' || cj.kind === 'comment') { j++; continue; }
      if (j !== i && cj.indent <= itemIndent) break;
      if (cj.kind === 'key' && cj.valueCol >= 0) {
        var sc = scanEntryText(lines[j], cj.valueCol);
        if (sc && cj.key === 'type') type = sc.text;
        if (sc && cj.key === 'source') source = { text: sc.text, line: j, col: sc.col };
      }
      j++;
    }
    return { type: type, source: source, next: j };
  }

  // Walks `text` the way every text-only reader below needs: classify() each
  // line, skip blanks and comments, and keep the stack of mapping keys that
  // enclose the current line. visit(c, i, lines, stack) runs for every other
  // line after the stack is popped and before a key line is pushed; it may
  // return a line index to carry on from (a long-form item it has read to its
  // end). Returns false if anything threw, so each caller keeps its own
  // "never throws" promise by returning its own empty answer.
  function walkKeyed(text, visit) {
    try {
      var lines = String(text == null ? '' : text).split('\n');
      var stack = [];
      for (var i = 0; i < lines.length; i++) {
        var c = classify(lines[i], i);
        if (c.kind === 'blank' || c.kind === 'comment') continue;
        while (stack.length && stack[stack.length - 1].indent > c.indent) stack.pop();
        if (stack.length && stack[stack.length - 1].indent === c.indent && c.kind === 'key') stack.pop();
        var next = visit(c, i, lines, stack);
        if (c.kind === 'key') stack.push({ indent: c.indent, key: c.key });
        if (typeof next === 'number') i = next - 1;
      }
    } catch (e) { return false; }
    return true;
  }

  // Whether the line just classified sits in a service's own `key:` list —
  // services -> <name> -> key.
  function underService(stack, key) {
    return stack.length >= 3 && stack[stack.length - 1].key === key && stack[stack.length - 3].key === 'services';
  }

  /**
   * hostPaths(text) -> [{path, line, col, len}]
   *
   * Every host-side path of a volume mount under a service — not a
   * top-level volumes: declaration, which names a Docker-managed volume
   * rather than a folder on disk. `line`/`col` are 0-based; `col` points
   * inside any surrounding quotes. Ordered by line then column. Never
   * throws: anything this cannot make sense of is simply left out.
   */
  function hostPaths(text) {
    var out = [];
    function visit(c, i, lines, stack) {
      if (c.kind === 'key') return;
      if (c.kind !== 'seq' || !c.sub) return;
      if (!underService(stack, 'volumes')) return;

      if (c.sub.kind === 'key') {
        // Long form over several lines: {type:, source:, target:, ...}.
        // Reading it is not folded into the ancestor stack above, which
        // exists to find volumes: blocks and has no business tracking a
        // mount's own keys — see readVolumeItem().
        var r = readVolumeItem(lines, i, c);
        if (r.source && (r.type === null || r.type === 'bind') && isHostPathLike(r.source.text)) {
          out.push({ path: r.source.text, line: r.source.line, col: r.source.col, len: r.source.text.length });
        }
        return r.next;
      }

      // Short form: "HOST:CONTAINER[:MODE]", possibly quoted whole.
      var scanned = scanEntryText(lines[i], c.contentCol);
      if (!scanned) return;
      var bits = splitOutsideVars(scanned.text);
      if (bits.length < 2) return;               // a bare container path: no host side
      var host = bits[0];
      if (!isHostPathLike(host)) return;          // a named volume, not a path
      out.push({ path: host, line: i, col: scanned.col, len: host.length });
    }
    if (!walkKeyed(text, visit)) return [];
    out.sort(function (a, b) { return a.line - b.line || a.col - b.col; });
    return out;
  }

  /**
   * namedVolumes(text) -> string[] of the distinct Docker-managed volume
   * names a service's volumes: list refers to (first-seen order, no
   * duplicates) — the mirror image of hostPaths(): a bind mount is a real
   * folder on the server, one of these is not, so PLAN_78's removal dialog
   * needs both lists to say plainly which is which. Walks the same
   * services -> volumes: shape hostPaths() does, for the same reason: no
   * line/column is needed here, so it does not share that function's body.
   */
  function namedVolumes(text) {
    var out = [];
    function visit(c, i, lines, stack) {
      if (c.kind === 'key') return;
      if (c.kind !== 'seq' || !c.sub) return;
      if (!underService(stack, 'volumes')) return;

      var name = null;
      if (c.sub.kind === 'key') {
        var r = readVolumeItem(lines, i, c);
        if (r.source && (r.type === null || r.type === 'volume') && !isHostPathLike(r.source.text)) {
          name = r.source.text;
        }
        if (name && out.indexOf(name) < 0) out.push(name);
        return r.next;
      }
      var scanned = scanEntryText(lines[i], c.contentCol);
      if (scanned) {
        var bits = splitOutsideVars(scanned.text);
        if (bits.length >= 2 && !isHostPathLike(bits[0])) name = bits[0];
      }
      if (name && out.indexOf(name) < 0) out.push(name);
    }
    if (!walkKeyed(text, visit)) return [];
    return out;
  }

  // A published port that names a real number/range, not a ${...} variable
  // compose only fills in at run time — the same reasoning isHostPathLike()
  // gives, and for the same reason: unresolvable is left out, not guessed.
  function isHostPortLike(s) {
    return !!s && s.indexOf('${') < 0;
  }

  // Compose's default protocol is tcp; folding an unstated one to that name
  // here means a bare "8080:80" and an explicit "8080:80/tcp" compare equal
  // wherever this feeds a clash check, instead of '' looking like a third
  // protocol of its own.
  function normalisePortProto(p) {
    p = (p || '').toLowerCase();
    return p === '' ? 'tcp' : p;
  }

  // Reads one long-form port item ({target:, published:, protocol:, ...})
  // starting at line i, whose dash-line classification is c — the port
  // sibling of readVolumeItem() just above, and for the same reason: a
  // mount and a port both spell out their fields over several lines, and
  // both need nothing more than "which line held source/published".
  function readPortItem(lines, i, c) {
    var itemIndent = c.indent, published = null, protocol = null, j = i;
    while (j < lines.length) {
      var cj = j === i ? c.sub : classify(lines[j], j);
      if (cj.kind === 'blank' || cj.kind === 'comment') { j++; continue; }
      if (j !== i && cj.indent <= itemIndent) break;
      if (cj.kind === 'key' && cj.valueCol >= 0) {
        var sc = scanEntryText(lines[j], cj.valueCol);
        if (sc && cj.key === 'published') published = { text: sc.text, line: j, col: sc.col };
        if (sc && cj.key === 'protocol') protocol = sc.text;
      }
      j++;
    }
    return { published: published, protocol: protocol, next: j };
  }

  /**
   * hostPorts(text) -> [{port, proto, line, col, len, service}]
   *
   * Every published host-side port of a service under `ports:` — `port` is
   * the number or range exactly as written (a range such as "8000-8010" is
   * returned whole, not expanded), `proto` is always 'tcp' or 'udp'/'sctp',
   * never blank. `line`/`col` are 0-based; `col` points inside any
   * surrounding quotes. `service` is the owning service's name, already on
   * hand from the ancestor stack below — a caller needs it to skip a port
   * belonging to a service with its own address on a macvlan/ipvlan network,
   * which takes no port on the server at all; that skip is the caller's own
   * to make, not this function's. A port compose itself would pick (no host
   * side at all) and one written as a ${...} variable (cannot be resolved
   * without running compose) are both left out rather than guessed at —
   * mirrors hostPaths() just above in every other respect, including never
   * parse()ing and never throwing.
   */
  function hostPorts(text) {
    var out = [];
    function visit(c, i, lines, stack) {
      if (c.kind === 'key') return;
      if (c.kind !== 'seq' || !c.sub) return;
      if (!underService(stack, 'ports')) return;

      if (c.sub.kind === 'key') {
        // Long form over several lines: {target:, published:, protocol:}.
        var r = readPortItem(lines, i, c);
        if (r.published && isHostPortLike(r.published.text)) {
          out.push({
            port: r.published.text, proto: normalisePortProto(r.protocol),
            line: r.published.line, col: r.published.col, len: r.published.text.length,
            service: stack[stack.length - 2].key
          });
        }
        return r.next;
      }

      // Short form: "[IP:]HOST:CONTAINER[/PROTO]", possibly quoted whole.
      var scanned = scanEntryText(lines[i], c.contentCol);
      if (!scanned) return;
      var proto = '', body = scanned.text;
      var slash = body.lastIndexOf('/');
      if (slash > 0 && /^[a-zA-Z]+$/.test(body.slice(slash + 1))) {
        proto = body.slice(slash + 1);
        body = body.slice(0, slash);
      }
      var bits = splitOutsideVars(body);
      if (bits.length < 2) return;                // container-only: nothing published
      // Same rule splitPortShort() above uses to place the host field when
      // an interface address is also present: the host is always the
      // second-to-last colon-separated bit, whatever leads it.
      var host = bits[bits.length - 2];
      if (!isHostPortLike(host)) return;
      var lead = bits.slice(0, bits.length - 2).join(':');
      var hostCol = scanned.col + (lead ? lead.length + 1 : 0);
      out.push({
        port: host, proto: normalisePortProto(proto), line: i, col: hostCol, len: host.length,
        service: stack[stack.length - 2].key
      });
    }
    if (!walkKeyed(text, visit)) return [];
    out.sort(function (a, b) { return a.line - b.line || a.col - b.col; });
    return out;
  }

  /**
   * containerNames(text) -> string[]
   *
   * Every container_name: value a service declares, in file order. Wanted
   * for the editor's clash check: a container an Unraid template made
   * carries no compose project label, and the docker-name fallback the
   * check otherwise relies on only matches "<project>-" or "<project>_" —
   * so a stack named the same as its own container (e.g. a stack "mariadb"
   * whose container is named exactly "mariadb") reads as a stranger holding
   * its port. Declaring the name here is proof of ownership, since docker
   * itself enforces container-name uniqueness. Same classify()-and-
   * ancestor-stack approach as hostPorts()/hostPaths() above, for the same
   * reason: it must work on a file mid-edit. Never throws.
   */
  function containerNames(text) {
    var out = [];
    function visit(c, i, lines, stack) {
      if (c.kind !== 'key') return;
      if (c.key === 'container_name' && c.valueCol >= 0 &&
          stack.length >= 2 && stack[stack.length - 2].key === 'services') {
        var scanned = scanEntryText(lines[i], c.valueCol);
        if (scanned && scanned.text !== '') out.push(scanned.text);
      }
    }
    if (!walkKeyed(text, visit)) return [];
    return out;
  }

  /* =====================================================================
   * The file's own names
   *
   * API.fileNames — every service, declared network/volume/secret/config,
   * and profile name the file itself writes, so the editor's autocomplete
   * can offer them alongside the fixed vocabulary — see REF_AT above and
   * valueSuggestions()/keySuggestions() below. Built from classify() alone,
   * the same reason hostPaths() just above gives: a suggestion is wanted
   * exactly when the file is mid-edit, which is exactly when parse() has
   * the least to say.
   * ===================================================================== */

  // The four top-level declaration blocks, and which fileNames() bucket each
  // one fills — a service's OWN networks:/secrets:/configs: never reaches
  // this, since its key sits three deep under services: rather than one
  // deep at the root, the same depth check hostPaths() uses to tell a
  // top-level volumes: block apart from a service's mount list.
  var DECL_BUCKET = { networks: 'networks', volumes: 'volumes', secrets: 'secrets', configs: 'configs' };

  /**
   * fileNames(text) -> {services, networks, volumes, secrets, configs, profiles}
   *
   * Each value is a plain array of names, deduplicated and in file order.
   * Never throws: anything this cannot make sense of is simply left out.
   */
  function fileNames(text) {
    var out = { services: [], networks: [], volumes: [], secrets: [], configs: [], profiles: [] };
    var seen = { services: {}, networks: {}, volumes: {}, secrets: {}, configs: {}, profiles: {} };

    // hasOwnProperty, not a plain lookup, for the reason vocab()/keyInfo()
    // above use it too: a service or volume called 'constructor' inherits a
    // truthy value from Object and would be dropped silently, and a
    // DECL_BUCKET miss on the same name would reach push() on nothing.
    function has(obj, k) { return Object.prototype.hasOwnProperty.call(obj, k); }

    function add(bucket, name) {
      if (name === '' || has(seen[bucket], name)) return;
      seen[bucket][name] = true;
      out[bucket].push(name);
    }

    function visit(c, i, lines, stack) {
      if (c.kind === 'key') {
        // A service name: a mapping key whose ancestor stack is exactly
        // ['services']. A declared name: a mapping key whose ancestor
        // stack is exactly one of the four top-level blocks.
        if (stack.length === 1 && stack[0].key === 'services') add('services', c.key);
        if (stack.length === 1 && has(DECL_BUCKET, stack[0].key)) add(DECL_BUCKET[stack[0].key], c.key);
        return;
      }
      if (c.kind !== 'seq' || !c.sub) return;

      // A profile name: a plain scalar item under services -> <name> ->
      // profiles. c.sub.kind === 'key' means the item is a block, not a
      // name, so it is skipped the same way a long-form volume item is
      // skipped by the check just below hostPaths()'s own equivalent.
      if (!underService(stack, 'profiles') || c.sub.kind === 'key') return;

      var scanned = scanEntryText(lines[i], c.contentCol);
      if (scanned) add('profiles', scanned.text);
    }

    if (!walkKeyed(text, visit)) return { services: [], networks: [], volumes: [], secrets: [], configs: [], profiles: [] };
    return out;
  }

  /**
   * refNames(names, kind, serviceName) -> string[]
   *
   * The one rule for offering a name from the file's own namespaces, shared
   * by the form (fromChoice()/serviceModeOptions() in stacks.js) and the
   * editor (refOptions() above): `default` is always offered as a network,
   * declared or not, because compose creates it regardless; and a service is
   * never offered as its own dependency or namespace-mate.
   */
  function refNames(names, kind, serviceName) {
    var out = (names || []).slice();
    if (kind === 'networks' && out.indexOf('default') < 0) out.push('default');
    if (kind === 'services') out = out.filter(function (n) { return n !== serviceName; });
    return out;
  }

  /* =====================================================================
   * Connections between services (PLAN_70 stage 1)
   *
   * API.detectLinks — a pure read of an already-built form: the three kinds
   * of connection between the services one compose file describes (a shared
   * secret, a shared folder, one part naming another). No writing, no DOM,
   * no server call — see PLAN_70's design section 1 for the exact rules and
   * section 2 for why a connection is named by service plus setting name or
   * host path rather than by a field's own id: that id carries a "#index",
   * a position in a list, which a reordered environment block would move
   * from under it.
   * ===================================================================== */

  // Literal values too common to mean anything on their own, regardless of
  // length — TZ=UTC and restart: unless-stopped are not a link between two
  // services, they are two services agreeing with the same manual.
  var LINK_BORING = { 'true': 1, 'false': 1, 'yes': 1, 'no': 1, 'none': 1, 'utc': 1,
                       'unless-stopped': 1, 'always': 1, 'on-failure': 1, '': 1 };

  function linkIsPath(v) { return /^(\.{1,2}\/|\/|~)/.test(v); }

  // The punctuation class deliberately excludes '/': a forward slash is what
  // a timezone name (Europe/London) or a path is built from, not what a
  // typed password is, and counting it would put an ordinary TZ value over
  // the three-classes line the boring-literal list can't catch on its own.
  function linkClassCount(v) {
    var n = 0;
    if (/[a-z]/.test(v)) n++;
    if (/[A-Z]/.test(v)) n++;
    if (/[0-9]/.test(v)) n++;
    if (/[^A-Za-z0-9\/]/.test(v)) n++;
    return n;
  }

  // Every service/network/volume/config/secret/image name the file itself
  // declares. A value equal to one of these belongs to kind 3 (naming a
  // part), not kind 1 (two services happening to hold the same text).
  function linkDeclaredNames(form) {
    var names = {};
    var d = form.declared || {};
    ['services', 'networks', 'volumes', 'secrets', 'configs'].forEach(function (k) {
      (d[k] || []).forEach(function (n) { names[n] = true; });
    });
    for (var i = 0; i < form.fields.length; i++) {
      var f = form.fields[i];
      if (f.service && f.binder === 'setting' && f.target === 'image' &&
          f.parts.value && f.parts.value.value) names[f.parts.value.value] = true;
    }
    return names;
  }

  // Whether a value clears the shared-secret floor: a box marked secret in
  // the file always counts; an unmarked one only counts when it looks
  // distinctive enough that two services typing the same thing is unlikely
  // to be chance. The boring-literal refusal applies either way — marking a
  // box secret does not make "true" a password.
  function linkQualifiesAsSecret(f, value, declaredNames) {
    if (LINK_BORING.hasOwnProperty(value.toLowerCase())) return false;
    // A value that reads a variable from outside the file is not a copy of a
    // secret — it is a pointer at one, and two services pointing at the same
    // variable already agree by construction and always will. Offering to
    // link them says nothing, and honouring that link would be worse than
    // useless: propagation writes a plain value, so keeping the pair "in
    // step" would replace BOTH pointers with a fixed string and quietly
    // detach the stack from its .env file. Checked ahead of f.sensitive
    // below, because marking a pointer as secret does not turn it into one.
    if (interpolates(value)) return false;
    if (f.sensitive) return true;
    if (value.length < 12) return false;
    if (linkIsPath(value)) return false;
    if (/^[0-9]+$/.test(value)) return false;
    if (declaredNames.hasOwnProperty(value)) return false;
    return linkClassCount(value) >= 3 || value.length >= 16;
  }

  function linkNormalisePath(p) {
    p = String(p || '');
    return p.length > 1 && p.charAt(p.length - 1) === '/' ? p.slice(0, -1) : p;
  }

  // Does `a` sit on top of `b` (or the reverse), split at a real path
  // boundary — "/mnt/user/media" must not match "/mnt/user/mediaserver".
  function linkNestedPaths(a, b) {
    if (b.length > a.length && b.indexOf(a + '/') === 0) return true;
    if (a.length > b.length && a.indexOf(b + '/') === 0) return true;
    return false;
  }

  // Host-position match for a value against a short (under 4 char) service
  // name: the whole value, or the host half of a URL or "host:port". A
  // short name is too common a substring to trust anywhere else in a value.
  // Case-insensitive, like Docker's own name resolution: a container answers
  // to its name in any case, so "SupStack-DB" typed as "supstack-db" is a
  // working address and not recognising it was a miss. Only NAMES are
  // treated this way — a shared secret is still compared exactly.
  function linkHostPosition(value, name) {
    value = String(value).toLowerCase();
    name = String(name).toLowerCase();
    if (value === name) return true;
    var m = /^[a-zA-Z][a-zA-Z0-9+.-]*:\/\/(?:[^\/@]*@)?([^\/:?#]+)/.exec(value);
    if (m) return m[1] === name;
    m = /^([^\/\s:]+):[0-9]+(?:\/\S*)?$/.exec(value);
    return !!m && m[1] === name;
  }

  // Whole-token match for a value against a service name of 4+ characters —
  // delimited by anything that is not a letter, digit, '-' or '_', or by the
  // start/end of the string, so "postgres" inside "my-postgres-db" misses
  // but "DB_HOST=postgres" and a bare "postgres" both hit.
  function linkTokenMatch(value, name) {
    var esc = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    // 'i' for the same reason as linkHostPosition() above — Docker resolves
    // a container's name whatever case it is written in.
    return new RegExp('(^|[^A-Za-z0-9_-])' + esc + '($|[^A-Za-z0-9_-])', 'i').test(value);
  }

  // links:/volumes_from: are not KEYS-table keys, so a service holding one
  // reaches the form as a single 'setting' field — a locked one (its raw
  // text is the whole list, one entry per line) unless it was written as one
  // bare scalar. Either way the name is the part before a ":alias"/":mode".
  function linkListNames(f) {
    var names = [];
    if (f.locked) {
      var lines = String(f.raw || '').split('\n');
      for (var i = 1; i < lines.length; i++) {          // line 0 is the key itself
        var m = /^\s*-\s*(.+)$/.exec(lines[i]);
        if (!m) continue;
        names.push(m[1].trim().replace(/^['"]|['"]$/g, '').split(':')[0].trim());
      }
    } else if (f.parts && f.parts.value && f.parts.value.value) {
      names.push(String(f.parts.value.value).split(':')[0].trim());
    }
    return names.filter(Boolean);
  }

  function linkSortKey(c) {
    return c.kind + '|' + (c.certainty || '') + '|' + (c.variant || '') + '|' +
      c.between.map(function (e) {
        return (e.service || '') + ':' + (e.environment || e.volume || '');
      }).join('|');
  }

  /**
   * detectLinks(form) -> [{kind, certainty, variant, between, fields}]
   *
   * Pure: reads `form` only, never writes it, never touches the page. See
   * the section comment above for what each connection object means and
   * PLAN_70's design for the rules. Deterministically ordered.
   */
  function detectLinks(form) {
    var out = [];
    if (!form || !form.fields) return out;

    var declaredNames = linkDeclaredNames(form);
    var serviceNames = {};
    (form.declared && form.declared.services || []).forEach(function (n) { serviceNames[n] = true; });

    var i, j, f;

    // ---- kind 1: a shared secret ---------------------------------------
    var byValue = {};
    for (i = 0; i < form.fields.length; i++) {
      f = form.fields[i];
      // f.from marks a list entry that already names a network/secret/
      // config/service by KEYS' own reference rules (networks:, depends_on:,
      // ...) — a structural pointer, not free text, and kind 3 already
      // covers it.
      if (!f.service || f.locked || f.absent || f.from || !f.parts || !f.parts.value || !f.target) continue;
      var val = f.parts.value.value;
      if (!val || !linkQualifiesAsSecret(f, val, declaredNames)) continue;
      var g = byValue[val] || (byValue[val] = { order: [], bySvc: {}, marked: false });
      if (f.sensitive) g.marked = true;
      if (!g.bySvc[f.service]) {
        g.bySvc[f.service] = { service: f.service, environment: f.target, id: f.id };
        g.order.push(f.service);
      }
    }
    Object.keys(byValue).forEach(function (val) {
      var g = byValue[val];
      if (g.order.length < 2) return;
      // Three or more services agreeing on an unmarked value is a
      // convention (TZ, PUID, a base image tag), not a link — but that
      // guess is only needed because nothing says otherwise. A box the file
      // marks secret is the author saying what it is, so a marked value
      // shared by three or more services (an app, its worker and its
      // database on one database password) is every pair, not none.
      if (g.order.length >= 3 && !g.marked) return;
      for (var pi = 0; pi < g.order.length; pi++) {
        for (var pj = pi + 1; pj < g.order.length; pj++) {
          var a = g.bySvc[g.order[pi]], b = g.bySvc[g.order[pj]];
          out.push({
            kind: 'secret', certainty: 'inferred',
            between: [{ service: a.service, environment: a.environment },
                      { service: b.service, environment: b.environment }],
            fields: [a.id, b.id]
          });
        }
      }
    });

    // ---- kind 2: a shared folder ----------------------------------------
    var volFields = [];
    for (i = 0; i < form.fields.length; i++) {
      f = form.fields[i];
      if (!f.service || f.locked || f.absent || f.binder !== 'volume') continue;
      if (!f.parts || !f.parts.host || !f.parts.host.value) continue;
      var hostVal = f.parts.host.value;
      if (!linkIsPath(hostVal)) continue;   // a named volume, not a folder on disk
      volFields.push({ service: f.service, path: linkNormalisePath(hostVal), id: f.id });
    }
    var folderSeen = {};
    for (i = 0; i < volFields.length; i++) {
      for (j = i + 1; j < volFields.length; j++) {
        var va = volFields[i], vb = volFields[j];
        if (va.service === vb.service) continue;
        var variant = va.path === vb.path ? 'same'
                    : linkNestedPaths(va.path, vb.path) ? 'nested' : null;
        if (!variant) continue;
        var fkey = [va.service + ':' + va.path, vb.service + ':' + vb.path].sort().join('|') + '|' + variant;
        if (folderSeen[fkey]) continue;
        folderSeen[fkey] = true;
        out.push({
          kind: 'folder', certainty: 'inferred', variant: variant,
          between: [{ service: va.service, volume: va.path }, { service: vb.service, volume: vb.path }],
          fields: [va.id, vb.id]
        });
      }
    }

    // ---- kind 3: one part naming another ---------------------------------
    var refSeen = {};
    function pushRef(certainty, sourceEndpoint, sourceFieldId, targetService) {
      if (!targetService || targetService === sourceEndpoint.service) return;
      if (!serviceNames.hasOwnProperty(targetService)) return;   // no such service — nothing to point at
      var key = certainty + '|' + sourceEndpoint.service + '|' + (sourceEndpoint.environment || '') +
                '|' + targetService;
      if (refSeen[key]) return;
      refSeen[key] = true;
      out.push({
        kind: 'reference', certainty: certainty,
        between: [sourceEndpoint, { service: targetService }],
        fields: [sourceFieldId, null]
      });
    }

    for (i = 0; i < form.fields.length; i++) {
      f = form.fields[i];
      if (!f.service) continue;

      // Declared — compose's own reference keys say so as fact.
      if (f.binder === 'list' && f.listKey === 'depends_on' && !f.locked && !f.absent) {
        pushRef('declared', { service: f.service }, f.id, f.target);
      }
      if (f.binder === 'setting' && f.target === 'network_mode' && !f.locked && f.parts.value) {
        var nm = /^service:(.+)$/.exec(f.parts.value.value || '');
        if (nm) pushRef('declared', { service: f.service }, f.id, nm[1].trim());
      }
      if (f.binder === 'setting' && (f.target === 'links' || f.target === 'volumes_from')) {
        linkListNames(f).forEach(function (name) { pushRef('declared', { service: f.service }, f.id, name); });
      }
    }

    // Inferred — another service's name inside a value, guarded by length.
    var svcList = Object.keys(serviceNames);
    for (i = 0; i < form.fields.length; i++) {
      f = form.fields[i];
      // Same f.from exclusion as kind 1 above — a depends_on/networks/etc.
      // entry is already a declared reference, not free text to re-guess at.
      if (!f.service || f.locked || f.absent || f.from || !f.parts || !f.parts.value || !f.target) continue;
      var v = f.parts.value.value;
      if (!v) continue;
      for (var si = 0; si < svcList.length; si++) {
        var sn = svcList[si];
        if (sn === f.service) continue;
        var hit = sn.length >= 4 ? linkTokenMatch(v, sn) : linkHostPosition(v, sn);
        if (hit) pushRef('inferred', { service: f.service, environment: f.target }, f.id, sn);
      }
    }

    return out.sort(function (a, b) {
      var ka = linkSortKey(a), kb = linkSortKey(b);
      return ka < kb ? -1 : ka > kb ? 1 : 0;
    });
  }

  /* =====================================================================
   * Connection records (PLAN_70 stage 3)
   *
   * x-unraid.links — a person's own click on a connection detectLinks()
   * found, confirming or rejecting it, written into the stack's own
   * metadata so it travels with the file. Every endpoint is named by
   * service plus setting name or host path (never by a field's own id,
   * whose "#index" moves when a list is reordered) — see the design's
   * section 2 and detectLinks()'s own section comment above.
   * ===================================================================== */

  // Two endpoints are the same connection when their naming matches —
  // never their file position. `undefined` fields on both sides count as
  // equal, so a bare {service} endpoint (a reference's whole-service
  // target) matches another bare endpoint for the same service.
  function linkEndpointEqual(a, b) {
    return (a.service || '') === (b.service || '') &&
           (a.stack || '') === (b.stack || '') &&
           (a.environment || '') === (b.environment || '') &&
           (a.volume || '') === (b.volume || '');
  }

  // secret/folder connections are an unordered pair — either side may have
  // been "a" or "b" when detectLinks built it. A reference connection is
  // not: its first endpoint is the one holding the pointing value, its
  // second the target, and swapping them would misname which side is which
  // (see $defs/link's per-kind rule in the schema).
  function linksSameConnection(kind, between, other) {
    if (kind === 'reference') {
      return linkEndpointEqual(between[0], other[0]) && linkEndpointEqual(between[1], other[1]);
    }
    return (linkEndpointEqual(between[0], other[0]) && linkEndpointEqual(between[1], other[1])) ||
           (linkEndpointEqual(between[0], other[1]) && linkEndpointEqual(between[1], other[0]));
  }

  /* =====================================================================
   * Cross-stack lookup (PLAN_70 stage 5) — two pure predicates only. The
   * server round trip (include/CrossLinks.php's link-match/link-creds),
   * the debounce, and the advice text itself all live in stacks.js, which
   * cannot be required from Node — but these two decisions are worth
   * proving in isolation, so they live here instead, the same way
   * detectLinks() above does for stage 1-4's own pure rules.
   * ===================================================================== */

  // A plain name, a dotted hostname, a bare IPv4, a "host:port", or a URL
  // — the shapes worth asking the server about at all. A pure number, a
  // boring literal (LINK_BORING above), a bind-mount path, or anything
  // holding whitespace never reaches it: stage 5's own "never on every
  // keystroke" rule, checked here rather than guessed at in stacks.js.
  function crossLooksLikeAddress(value) {
    if (typeof value !== 'string' || !value || /\s/.test(value) || value.length > 253) return false;
    if (LINK_BORING.hasOwnProperty(value.toLowerCase())) return false;
    if (linkIsPath(value)) return false;
    if (/^[0-9]+$/.test(value)) return false;
    return /^[A-Za-z0-9][A-Za-z0-9_.-]*(:[0-9]+)?$/.test(value) ||
           /^[A-Za-z][A-Za-z0-9+.-]*:\/\//.test(value);
  }

  // Never assume reachability from a name match (PLAN_70 10.5): a
  // 'service-name'/'container-name' candidate is only real when the server
  // also named the shared network; a 'port' candidate needs no network at
  // all — see CrossLinks.php's own route 2. The server already refuses to
  // return a name match with no shared network, so this never actually
  // drops anything under the server as it stands today — but this file
  // does not get to assume that stays true, so the check is made anyway.
  function crossReachableCandidates(candidates) {
    return (candidates || []).filter(function (c) {
      // 'fixed-address' (PLAN_94 part B) needs no shared network: the service
      // holds its own address on the LAN, so what carries the traffic is the
      // network the server itself is on, not one Docker arranged.
      return c && (c.via === 'port' || c.via === 'fixed-address' ||
        ((c.via === 'service-name' || c.via === 'container-name') && c.network));
    });
  }

  // Which of a CONNECTING service's own setting names is its username and
  // its password, given the well-known-images table entry for its own
  // image — PLAN_70 10.2's "the same way" rule applied to the destination
  // side (a database pointing at another, in a replica or cluster setup,
  // is the real case this catches). `entry` is db-images.js's own
  // lookupImage() result, or null/undefined for an image nothing
  // recognises; `ownNames` is the plain list of setting names the service
  // actually has. Priority-ordered exactly like the target side: the
  // first name in entry.user/entry.password this service actually has
  // wins. Never invents a name `ownNames` does not already hold, and
  // answers {} outright for an unrecognised image — stacks.js's own
  // picker (crossOwnFields()) is what a person uses instead of a guess.
  function crossOwnSlots(entry, ownNames) {
    var out = {};
    if (!entry) return out;
    var names = ownNames || [];
    ['user', 'password'].forEach(function (slot) {
      var candidates = entry[slot] || [];
      for (var i = 0; i < candidates.length; i++) {
        if (names.indexOf(candidates[i]) >= 0) { out[slot] = candidates[i]; return; }
      }
    });
    return out;
  }

  /**
   * Reads x-unraid.links into an array of {index, kind, state, between}
   * records. Malformed entries — an unknown kind/state, a between that is
   * not exactly two endpoints, an endpoint with no service — are skipped
   * rather than thrown on, the same forgiving rule readSections() above
   * follows: this runs on every render of a file somebody may have
   * hand-edited. `index` is this entry's position in the sequence at the
   * moment it was read — good only until the next write, never carried
   * across one (splice() re-parses the whole document; see ensurePath's
   * own comment on why a held position goes stale).
   */
  function readLinks(doc) {
    var out = [];
    if (!doc.root || doc.root.kind !== 'map') return out;
    var xu = doc.root.pairs['x-unraid'];
    var pair = xu && xu.value && xu.value.kind === 'map' ? xu.value.pairs['links'] : null;
    var seq = pair && pair.value && pair.value.kind === 'seq' ? pair.value : null;
    if (!seq) return out;

    for (var i = 0; i < seq.items.length; i++) {
      var v = seq.items[i].value;
      if (!v || v.kind !== 'map') continue;

      var kindV = v.pairs['kind'], stateV = v.pairs['state'], betweenV = v.pairs['between'];
      var kind = kindV && kindV.value && kindV.value.kind === 'scalar' ? kindV.value.value : null;
      var state = stateV && stateV.value && stateV.value.kind === 'scalar' ? stateV.value.value : null;
      if (kind !== 'secret' && kind !== 'folder' && kind !== 'reference') continue;
      if (state !== 'confirmed' && state !== 'rejected') continue;

      var betweenSeq = betweenV && betweenV.value && betweenV.value.kind === 'seq' ? betweenV.value : null;
      if (!betweenSeq || betweenSeq.items.length !== 2) continue;

      var eps = [], bad = false;
      for (var e = 0; e < 2 && !bad; e++) {
        var ev = betweenSeq.items[e].value;
        if (!ev || ev.kind !== 'map' || !ev.pairs['service']) { bad = true; break; }
        var ep = {};
        ['service', 'stack', 'environment', 'volume'].forEach(function (k) {
          var p = ev.pairs[k];
          if (p && p.value && p.value.kind === 'scalar') ep[k] = p.value.value;
        });
        eps.push(ep);
      }
      if (bad) continue;

      out.push({ index: i, kind: kind, state: state, between: eps });
    }
    return out;
  }

  /**
   * The recorded state of one connection — 'confirmed', 'rejected', or null
   * when nothing has been recorded for it. Shared by applyLinkAdvice() (to
   * decide how a detected connection reads) and setLinkState() below (to
   * find whether it is adding a first record or updating one already there).
   */
  function linkState(doc, kind, between) {
    var recs = readLinks(doc);
    for (var i = 0; i < recs.length; i++) {
      if (recs[i].kind === kind && linksSameConnection(kind, recs[i].between, between)) return recs[i].state;
    }
    return null;
  }

  // The live field naming a setting or host-path endpoint, or null — the
  // same lookup linkEndpointLive() needs to answer a yes/no, and the
  // propagation offer (PLAN_70 stage 4) needs to answer "which box". Never
  // by file position: `ep` is named by service plus setting name or host
  // path, exactly as detectLinks() first reported it (see the design's
  // section 2), so a reordered list cannot make this miss. Excluded exactly
  // the way detectLinks() excluded a field when it first found the
  // connection (locked, absent, or a structural reference field via
  // `from`). A bare endpoint (no environment/volume — a reference's
  // whole-service target) has no single field to return and always answers
  // null; callers wanting that case check `form.declared.services` instead.
  function fieldForEndpoint(form, ep) {
    if (!form || !ep || !ep.service) return null;
    if (ep.environment !== undefined) {
      for (var i = 0; i < form.fields.length; i++) {
        var f = form.fields[i];
        if (f.service === ep.service && !f.locked && !f.absent && !f.from && f.target === ep.environment) return f;
      }
      return null;
    }
    if (ep.volume !== undefined) {
      for (var j = 0; j < form.fields.length; j++) {
        var fv = form.fields[j];
        if (fv.service === ep.service && fv.binder === 'volume' && !fv.locked && !fv.absent &&
            fv.parts && fv.parts.host && linkNormalisePath(fv.parts.host.value) === linkNormalisePath(ep.volume)) {
          return fv;
        }
      }
      return null;
    }
    return null;
  }

  // Whether an endpoint still names something the file actually has — the
  // presence check behind staleLinks() below. A bare endpoint (a
  // reference's whole-service target) is live as long as the service is
  // still declared; one naming a setting or a host path is live only while
  // fieldForEndpoint() above can still find it.
  function linkEndpointLive(form, ep) {
    if (!form || !ep || !ep.service) return false;
    // A cross-stack endpoint (PLAN_70 stage 5's `stack` key) names a service
    // in a DIFFERENT file — this function reads only the one form on screen,
    // so it has no way to check one, and calling it stale would misreport
    // every reference this feature ever records as broken the moment it is
    // written. Always live, from this file's point of view.
    if (ep.stack !== undefined) return true;
    var declared = (form.declared && form.declared.services) || [];
    if (declared.indexOf(ep.service) < 0) return false;
    if (ep.environment !== undefined || ep.volume !== undefined) return !!fieldForEndpoint(form, ep);
    return true;   // a bare endpoint names the whole service, which is live
  }

  /**
   * confirmedPartners(doc, kind, ep) -> [endpoint, ...]
   *
   * The other side of every CONFIRMED `kind` connection touching `ep` — the
   * propagation offer (PLAN_70 stage 4) only ever acts on a link a person
   * has actually confirmed, never a suspicion. Matched by endpoint naming,
   * the same rule linkState()/setLinkState() already use above — never by
   * file position.
   */
  function confirmedPartners(doc, kind, ep) {
    var recs = readLinks(doc);
    var out = [];
    for (var i = 0; i < recs.length; i++) {
      var r = recs[i];
      if (r.kind !== kind || r.state !== 'confirmed') continue;
      if (linkEndpointEqual(r.between[0], ep)) out.push(r.between[1]);
      else if (linkEndpointEqual(r.between[1], ep)) out.push(r.between[0]);
    }
    return out;
  }

  /**
   * staleLinks(doc, form) -> the readLinks() records naming a service,
   * setting or host path this file no longer has — shown, never dropped
   * (rule 2): pruning somebody's annotation because the file moved on is
   * exactly the harm it forbids. Removing one is the person's own click,
   * via setLinkState(doc, record.kind, record.between, null).
   */
  function staleLinks(doc, form) {
    var recs = readLinks(doc);
    var out = [];
    for (var i = 0; i < recs.length; i++) {
      var r = recs[i];
      if (linkEndpointLive(form, r.between[0]) && linkEndpointLive(form, r.between[1])) continue;
      out.push(r);
    }
    return out;
  }

  // One endpoint's block-style lines, indented so its own "- service: …"
  // dash sits at `dashIndent`. Block style throughout, not the flow braces
  // the design doc's own prose examples use — emitScalar's quoting rules
  // are only proven for a key: value line, and a value holding a comma or
  // brace would need flow-specific escaping this does not attempt. The
  // schema reads either shape the same way, since both parse to the same
  // structure.
  function linkBetweenLines(dashIndent, ep) {
    var sv = emitScalar(ep.service, 'plain', false);
    if (sv === null) return null;
    var lines = [pad(dashIndent) + '- service: ' + sv];
    var extra = ['stack', 'environment', 'volume'];
    for (var i = 0; i < extra.length; i++) {
      var k = extra[i];
      if (ep[k] === undefined) continue;
      var sc = emitScalar(ep[k], 'plain', false);
      if (sc === null) return null;
      lines.push(pad(dashIndent + 2) + k + ': ' + sc);
    }
    return lines;
  }

  // One whole link entry's lines, dash at `dashIndent` — kind and state are
  // always one of the schema's own enum words, so they need no quoting.
  function linkEntryLines(dashIndent, kind, state, between) {
    var lines = [pad(dashIndent) + '- kind: ' + kind,
                 pad(dashIndent + 2) + 'state: ' + state,
                 pad(dashIndent + 2) + 'between:'];
    for (var i = 0; i < between.length; i++) {
      var epLines = linkBetweenLines(dashIndent + 4, between[i]);
      if (!epLines) return null;
      lines = lines.concat(epLines);
    }
    return lines;
  }

  // Appends one new entry to x-unraid.links, creating the key — and the
  // list's first entry with it, never one without the other — exactly the
  // way addItem() above handles a service's own missing list key.
  function appendLinkEntry(doc, xuPair, kind, state, between) {
    var map = xuPair.value && xuPair.value.kind === 'map' ? xuPair.value : null;
    var pair = map ? map.pairs['links'] : null;
    var v = pair ? pair.value : null;

    // Anything already there that is not a list, we do not write into.
    if (v && v.kind !== 'seq') return false;

    if (v && v.kind === 'seq') {
      var lines1 = linkEntryLines(v.indent, kind, state, between);
      if (!lines1) return false;
      splice(doc, v.end, 0, lines1);
      return true;
    }

    if (pair) {                                  // "links:" with nothing under it
      var lines2 = linkEntryLines(pair.indent + 2, kind, state, between);
      if (!lines2) return false;
      splice(doc, pair.end, 0, lines2);
      return true;
    }

    // links: is not there at all — write the key and its first entry
    // together, so the file is never left holding one with nothing under it.
    var indent = map ? map.indent : xuPair.indent + 2;
    var lines3 = linkEntryLines(indent + 2, kind, state, between);
    if (!lines3) return false;
    splice(doc, map ? map.end : xuPair.end, 0, [pad(indent) + 'links:'].concat(lines3));
    return true;
  }

  // Removes one x-unraid.links entry by its (just-read) index, collapsing
  // links: — and x-unraid: with it — when the entry removed was the last
  // one left, the same "never leave a key with nothing under it" rule
  // removeSectionEntry follows for x-unraid.sections.
  function removeLinkAt(doc, index) {
    if (!doc.root || doc.root.kind !== 'map') return false;
    var xu = doc.root.pairs['x-unraid'];
    var linksPair = xu && xu.value && xu.value.kind === 'map' ? xu.value.pairs['links'] : null;
    var seq = linksPair && linksPair.value && linksPair.value.kind === 'seq' ? linksPair.value : null;
    var item = seq && seq.items[index];
    if (!item) return false;

    if (seq.items.length === 1) {
      spliceBlock(doc, xu.value.keys.length === 1 ? xu.leadStart : linksPair.leadStart,
                       xu.value.keys.length === 1 ? xu.end : linksPair.end);
      return true;
    }

    spliceBlock(doc, item.leadStart, item.end);
    return true;
  }

  /**
   * Adds, updates, or removes one x-unraid.links entry — a person's click
   * confirming or rejecting a connection detectLinks() found, or (state
   * null) withdrawing an existing record back to "no opinion", the way back
   * from a mis-click that section 5's two buttons both need. `between` must
   * be the exact pair detectLinks() reported, named by service plus setting
   * name or host path — never by line position, so a reordered list cannot
   * make this miss the record it should update.
   *
   * Refuses a `declared` connection outright: depends_on, network_mode:
   * service:, links: and volumes_from: are facts read straight from the
   * file, so there is nothing for a person to confirm or reject.
   *
   * Re-confirming (or re-rejecting) an already-recorded pair updates that
   * one entry's state in place — matched by endpoint naming, never
   * position — rather than appending a second record for the same pair.
   *
   * Built on ensurePath exactly as writeSectionEntry() is, including its
   * own snapshot-and-roll-back: a failure part-way through restores the
   * file rather than leaving a half-built x-unraid/links behind.
   *
   * -> { ok: false, error: '<what to do next>' }
   */
  function setLinkState(doc, kind, certainty, between, state) {
    if (certainty === 'declared') {
      return { ok: false, error: 'This connection is read straight from the file, so there is nothing to confirm or reject.' };
    }

    var before = doc.lines.slice();
    function refuse(msg) {
      doc.lines = before;
      splice(doc, 0, 0, []);
      return { ok: false, error: msg };
    }

    var existing = null;
    var recs = readLinks(doc);
    for (var ri = 0; ri < recs.length; ri++) {
      if (recs[ri].kind === kind && linksSameConnection(kind, recs[ri].between, between)) { existing = recs[ri]; break; }
    }

    if (state === null) {
      if (!existing) return { ok: true };   // nothing recorded — nothing to withdraw
      return removeLinkAt(doc, existing.index) ? { ok: true }
        : refuse('That connection record is written in a way the form cannot remove — edit it in the Compose view instead.');
    }

    if (existing) {
      var xu = doc.root.pairs['x-unraid'];
      var stateNode = xu.value.pairs['links'].value.items[existing.index].value.pairs['state'];
      var done = stateNode && stateNode.value && stateNode.value.kind === 'scalar' &&
        writeScalar(doc, scalarSpot(stateNode.value), state, 'plain');
      return done ? { ok: true }
        : refuse('That connection record is written in a way the form cannot update — edit it in the Compose view instead.');
    }

    var pair = ensurePath(doc, function () {
      return doc.root && doc.root.kind === 'map'
             ? { indent: -2, value: doc.root, end: doc.root.end } : null;
    }, ['x-unraid'], 'x-unraid');
    if (!pair || (pair.value && pair.value.kind !== 'map')) {
      return refuse('The x-unraid block in this file is written in a way the form cannot add to — set this up in the Compose view instead.');
    }

    return appendLinkEntry(doc, pair, kind, state, between)
      ? { ok: true }
      : refuse('This connection could not be written — edit it in the Compose view instead.');
  }

  /* =====================================================================
   * File references
   *
   * API.fileRefs — every place a compose file names a file that is meant to
   * sit beside it in the stack's own folder: a service's env_file, a build
   * context or Dockerfile, a bind-mounted volume's host side, and a
   * top-level secrets:/configs: entry's file:. Built the same way as
   * hostPaths() just above — classify() and an ancestor-key stack, never
   * parse() — because this has to survive running on a file mid-edit too.
   *
   * Only relative references are reported; an absolute path lives somewhere
   * else on the server and is not this stack's folder to carry along. A
   * leading "./" is stripped so "./x" and "x" come back as the one file.
   * ===================================================================== */

  // Quote-strip and relativise one scalar. Returns null for an absolute
  // path — this exists to find files the stack's own folder holds, not
  // anything else on the server.
  function relFile(s) {
    if (s == null || s === '' || s.charAt(0) === '/') return null;
    var rel = s.slice(0, 2) === './' ? s.slice(2) : s;
    // "env_file:" with nothing after it, and a bare "./", both land here.
    // Neither names a file, and an empty name would match the compose tab's
    // own empty data-file and claim the compose file was referenced.
    return rel === '' ? null : rel;
  }

  function pushFileRef(out, raw, service, where) {
    var rel = relFile(raw);
    if (rel !== null) out.push({ file: rel, service: service, where: where });
  }

  // x-unraid.icon holds a file only some of the time — a selfh.st catalogue
  // name, a URL and a Font Awesome glyph (fa-something) are all legal values
  // too, and none of those names a file the stack's own folder holds. Same
  // glyph shape Icons.php's own resolver tests.
  function isIconFileValue(s) {
    return s != null && s !== '' && !/^https?:\/\//i.test(s) && !/^fa-[a-z0-9-]+$/i.test(s);
  }

  function pushIconRef(out, raw, service) {
    if (!isIconFileValue(raw)) return;
    var rel = relFile(raw);
    if (rel !== null) out.push({ file: rel, service: service, where: 'icon' });
  }

  /**
   * fileRefs(text) -> [{file, service, where}]
   *
   * `where` is one of 'env_file', 'secret', 'config', 'build', 'volume',
   * 'include', 'icon'. `service` is the owning service, or '' for a
   * top-level secrets:/configs:/include:/x-unraid.icon entry, which names no
   * service. Never throws: anything this cannot make sense of is simply
   * left out.
   */
  function fileRefs(text) {
    var out = [];
    function visit(c, i, lines, stack) {
      // services -> <name> is always stack[0]/stack[1] once inside it,
      // since every other top-level key (volumes:, secrets:, ...) pops
      // "services" off the moment its own indent-0 key is reached.
      var svc = (stack.length >= 2 && stack[0].key === 'services') ? stack[1].key : null;

      if (c.kind === 'key') {
        // A service's env_file: written as a single scalar, not a list.
        if (svc !== null && stack.length === 2 && c.key === 'env_file' && c.valueCol >= 0) {
          var sc1 = scanEntryText(lines[i], c.valueCol);
          if (sc1) pushFileRef(out, sc1.text, svc, 'env_file');
        }
        // build:'s own context:/dockerfile: keys — long form only. A bare
        // "build: ." names a directory, not a file, so the short form is
        // left out rather than reported as one.
        if (svc !== null && stack.length === 3 && stack[2].key === 'build' &&
            (c.key === 'context' || c.key === 'dockerfile') && c.valueCol >= 0) {
          var sc2 = scanEntryText(lines[i], c.valueCol);
          if (sc2) pushFileRef(out, sc2.text, svc, 'build');
        }
        // Top-level secrets:/configs: <name>: file: — never seen under
        // services, so this names no service.
        if (stack.length === 2 && (stack[0].key === 'secrets' || stack[0].key === 'configs') &&
            c.key === 'file' && c.valueCol >= 0) {
          var sc3 = scanEntryText(lines[i], c.valueCol);
          if (sc3) pushFileRef(out, sc3.text, '', stack[0].key === 'secrets' ? 'secret' : 'config');
        }
        // Top-level include:, written as a single scalar. Names no service —
        // an include sits above the services: block, not inside one.
        if (stack.length === 0 && c.key === 'include' && c.valueCol >= 0) {
          var sc4 = scanEntryText(lines[i], c.valueCol);
          if (sc4) pushFileRef(out, sc4.text, '', 'include');
        }
        // The document root's own x-unraid.icon. Names no service.
        if (stack.length === 1 && stack[0].key === 'x-unraid' &&
            c.key === 'icon' && c.valueCol >= 0) {
          var sc5 = scanEntryText(lines[i], c.valueCol);
          if (sc5) pushIconRef(out, sc5.text, '');
        }
        // A service's own x-unraid.icon, overriding the root one.
        if (svc !== null && stack.length === 3 && stack[2].key === 'x-unraid' &&
            c.key === 'icon' && c.valueCol >= 0) {
          var sc6 = scanEntryText(lines[i], c.valueCol);
          if (sc6) pushIconRef(out, sc6.text, svc);
        }
        return;
      }

      if (c.kind !== 'seq' || !c.sub) return;

      // Top-level include:, written as a list. Each entry can also be a map
      // (- path: other.yaml, with extra keys) — left unread rather than
      // guessed at, same as env_file's own long form just below.
      if (stack.length === 1 && stack[0].key === 'include') {
        if (c.sub.kind !== 'key') {
          var inc = scanEntryText(lines[i], c.contentCol);
          if (inc) pushFileRef(out, inc.text, '', 'include');
        }
        return;
      }

      // A service's env_file: written as a list. The compose spec also
      // allows a long form here (- path: .env, required: false); that is
      // deliberately left unread rather than guessed at.
      if (svc !== null && stack.length === 3 && stack[2].key === 'env_file') {
        if (c.sub.kind !== 'key') {
          var ef = scanEntryText(lines[i], c.contentCol);
          if (ef) pushFileRef(out, ef.text, svc, 'env_file');
        }
        return;
      }

      // A service's volumes: list — the same host-side extraction as
      // hostPaths() above, restricted to a relative path and attributed
      // to the enclosing service.
      if (svc !== null && stack.length === 3 && stack[2].key === 'volumes') {
        if (c.sub.kind === 'key') {
          var r = readVolumeItem(lines, i, c);
          if (r.source && (r.type === null || r.type === 'bind') && isHostPathLike(r.source.text)) {
            pushFileRef(out, r.source.text, svc, 'volume');
          }
          return r.next;
        }
        var scanned = scanEntryText(lines[i], c.contentCol);
        if (scanned) {
          var bits = splitOutsideVars(scanned.text);
          if (bits.length >= 2 && isHostPathLike(bits[0])) pushFileRef(out, bits[0], svc, 'volume');
        }
      }
    }
    if (!walkKeyed(text, visit)) return [];
    return out;
  }

  /* =====================================================================
   * Variable references
   *
   * API.varRefs — every ${NAME}/$NAME placeholder a compose file uses, so
   * the editor can flag one nothing will ever fill in. A variable is a
   * variable wherever it sits on the line, so unlike hostPaths()/fileRefs()
   * above this needs no ancestor-key stack — just a left-to-right walk over
   * the raw text, which is also why a placeholder inside a quoted string is
   * still picked up: going through the parser would only lose the column.
   *
   * $$ is compose's own escape for a literal dollar sign and names nothing,
   * so "$$FOO" is not a reference to FOO. ${NAME:-x} and ${NAME-x} give
   * compose a fallback value; ${NAME:?msg} and ${NAME?msg} make compose
   * refuse to start rather than carry on silently. All four count as
   * "filled" here, because either way something already tells the user what
   * is missing — the case this scan exists to catch is the bare
   * ${NAME}/$NAME that fails with nothing said at all.
   * ===================================================================== */

  // \$ then one of: \$ (escaped, names nothing) | {NAME with an optional
  // :-/-/:?/? default or error clause} | a bare NAME. The bare alternative
  // can match zero characters, so every '$' in the line is accounted for —
  // the scan can never stall on one it does not understand.
  var VAR_RE = /\$(?:\$|\{([A-Za-z0-9_]*)((?::-|-|:\?|\?)[^}]*)?\}|([A-Za-z0-9_]*))/g;

  /**
   * varRefs(text) -> [{name, line, col, len, filled}]
   *
   * `line`/`col` are 0-based, matching hostPaths()/fileRefs() above; `col`
   * and `len` cover the whole placeholder as written, "${NAME}" braces
   * included, so a caller can underline exactly what is on screen. Already
   * in line-then-column order because the scan itself walks the file top to
   * bottom and each line left to right — no separate sort is needed.
   *
   * An unterminated "${NAME" and an empty "${}" both come back as nothing:
   * this reads the syntax that is actually there rather than guessing at
   * what was meant, the same rule sealed regions follow elsewhere in this
   * file. Never throws: anything this cannot make sense of is left out.
   */
  function varRefs(text) {
    var out = [];
    try {
      text = String(text == null ? '' : text);
      var lines = text.split('\n');

      for (var i = 0; i < lines.length; i++) {
        var line = lines[i];
        var c = classify(line, i);
        if (c.kind === 'blank' || c.kind === 'comment') continue;

        VAR_RE.lastIndex = 0;
        var m;
        while ((m = VAR_RE.exec(line))) {
          if (m[0] === '$$') continue;                // an escaped dollar, not a reference
          var name = m[1] !== undefined ? m[1] : m[3];
          if (name === '') continue;                   // "${}", or a lone "$" naming nothing
          var filled = m[1] !== undefined && m[2] !== undefined;
          out.push({ name: name, line: i, col: m.index, len: m[0].length, filled: filled });
        }
      }
    } catch (e) {
      return [];
    }
    return out;
  }

  /* =====================================================================
   * PLAN_76/98: redacting a copy that leaves
   *
   * API.redactText — the span-based redactor. It used to live inside
   * stacks.js's Sanitise screenshot pass, where node could never load it to
   * prove it works; it moved here so tests/export_redact.js can run it
   * against the round-trip corpus directly. Sanitise now calls this with
   * '**REDACTED**' so its own behaviour is unchanged; export calls it with
   * 'REPLACE-ME' and its own tick-built `pick`.
   *
   * The file is never re-parsed or re-serialised: every field already
   * carries the exact {line, col, len} span its value came from (`.spot`,
   * set once by the parser), so this only ever punches holes in the text it
   * was given. Two parts that share one scalar — a port written
   * "8096:8097" is one span for both the host and container halves — are
   * only ever replaced once, and spans on one line are replaced right to
   * left so replacing one cannot shift the next along.
   * ===================================================================== */

  function defaultRedactPick(f, partKey) {
    // A variable's NAME is not the secret — hiding ADMIN_TOKEN as well as
    // its value makes the screenshot/export unreadable for no gain.
    return !!f.sensitive && partKey !== 'name';
  }

  /**
   * redactText(text, fields, opts) -> redacted text
   *
   * `fields` is a model's field list (MODEL.fields' own shape). `opts.pick`
   * (field, partKey) -> boolean chooses which parts are blanked; left out,
   * it is today's Sanitise rule (every sensitive field, minus its name).
   * `opts.placeholder` is the replacement text, default '**REDACTED**'.
   * `opts.report`, when given an array, gets one description pushed per
   * span actually blanked — the export summary's "every value that was
   * blanked" line reads from this rather than recomputing it.
   */
  function redactText(text, fields, opts) {
    opts = opts || {};
    var placeholder = opts.placeholder || '**REDACTED**';
    var pick = opts.pick || defaultRedactPick;
    var report = opts.report;

    var lines = String(text == null ? '' : text).split('\n');
    var seen = {}, byLine = {};

    (fields || []).forEach(function (f) {
      var parts = f.parts || {};
      Object.keys(parts).forEach(function (k) {
        if (!pick(f, k)) return;
        var p = parts[k];
        var s = p && p.spot;
        if (!s) return;
        // Both halves of "8096:8097" share one scalar, so the same span
        // would otherwise be replaced — and reported — twice.
        var key = s.line + ':' + s.col;
        if (seen[key]) return;
        seen[key] = true;
        (byLine[s.line] = byLine[s.line] || []).push(s);
        if (report) report.push((f.service ? f.service + ': ' : '') + (f.title || f.target || k));
      });
    });

    Object.keys(byLine).forEach(function (n) {
      // Right to left, so replacing one span cannot shift the column of the
      // next one along the same line.
      var spots = byLine[n].sort(function (a, b) { return b.col - a.col; });
      var line = lines[n];
      spots.forEach(function (s) {
        line = line.slice(0, s.col) + placeholder + line.slice(s.col + s.len);
      });
      lines[n] = line;
    });

    return lines.join('\n');
  }

  // A NAME=VALUE line, an optional leading "export " kept as written, and
  // everything after the first "=" taken as the value whole — quotes and
  // all, so replacing it drops the quoting along with the secret rather
  // than leaving an orphaned quote either side of the placeholder.
  var ENV_LINE_RE = /^(\s*)(export\s+)?([A-Za-z_][A-Za-z0-9_]*)=(.*)$/;

  /**
   * redactEnv(text, pick, opts) -> rewritten text
   *
   * Line by line, exactly as .env is: a comment, a blank line or anything
   * that does not parse as NAME=VALUE is copied through untouched and in
   * place — never guessed at, never dropped, never reordered. `pick(name)`
   * decides which names are blanked. `opts.placeholder`/`opts.report` work
   * the same as redactText's.
   */
  function redactEnv(text, pick, opts) {
    opts = opts || {};
    var placeholder = opts.placeholder || '**REDACTED**';
    var report = opts.report;

    var lines = String(text == null ? '' : text).split('\n');
    var out = lines.map(function (line) {
      var trimmed = line.replace(/^\s+/, '');
      if (trimmed === '' || trimmed.charAt(0) === '#') return line;

      var m = ENV_LINE_RE.exec(line);
      if (!m) return line;                 // unparsable — shown to be read, not guessed at

      var name = m[3];
      if (!pick(name)) return line;

      if (report) report.push(name);
      return m[1] + (m[2] || '') + name + '=' + placeholder;
    });

    return out.join('\n');
  }

  /**
   * secretEnvNames(model) -> [name, ...]
   *
   * Every .env entry name read by a compose setting the model already
   * marks sensitive, so export can tick that entry too without asking the
   * export screen to guess: a value that reaches outside the file is
   * already recognised by interpolates()/varRefs() above, this just asks
   * the question of the sensitive fields alone.
   */
  function secretEnvNames(model) {
    var names = {};
    ((model && model.fields) || []).forEach(function (f) {
      if (!f.sensitive) return;
      var parts = f.parts || {};
      Object.keys(parts).forEach(function (k) {
        if (k === 'name') return;
        var p = parts[k];
        var v = p && p.value;
        if (v == null || !interpolates(v)) return;

        VAR_RE.lastIndex = 0;
        var m;
        while ((m = VAR_RE.exec(String(v)))) {
          if (m[0] === '$$') continue;
          var name = m[1] !== undefined ? m[1] : m[3];
          if (name) names[name] = true;
        }
      });
    });
    return Object.keys(names);
  }

  /* =====================================================================
   * Pinning an image to a digest
   *
   * API.pinnedImageRef — turns an image reference plus a fingerprint (what
   * `docker inspect` calls a digest) into the reference that pins it. Pure
   * and requireable from node, unlike the front end that will call it, so
   * this is the one place the rule can be proved rather than eyeballed —
   * see tests/pin_image.js.
   * ===================================================================== */

  // The shape docker itself prints for a digest, and the only shape this
  // project ever records — anything else is not a fingerprint worth
  // trusting.
  var DIGEST_RE = /^[a-z0-9+._-]+:[0-9a-f]{32,}$/;

  /**
   * pinnedImageRef(ref, digest) -> {ok, ref} or {ok:false, why}
   *
   * Never throws: an input this cannot make sense of comes back as a
   * refusal, the same contract stashLinesOk() follows above.
   */
  function pinnedImageRef(ref, digest) {
    try {
      if (typeof digest !== 'string' || !DIGEST_RE.test(digest)) {
        return { ok: false, why: 'This does not look like an image fingerprint. Pull the image again and try pinning once that finishes.' };
      }

      // Only a genuine string is a reference — a number or an object has no
      // business being coerced into one (String(42) is "42", not empty, so
      // it would otherwise sail through the emptiness check below).
      ref = (typeof ref === 'string' ? ref : '').trim();
      if (ref === '') {
        return { ok: false, why: 'There is no image set on this service yet. Choose an image before pinning it.' };
      }

      // Split off any existing pin first. A digest itself contains a colon
      // (e.g. "sha256:abcd…"), so the tag separator below must be found in
      // the part before "@" — searching the whole string would sometimes
      // find the colon inside an old digest instead of the real tag one.
      var atIdx = ref.indexOf('@');
      var base = atIdx >= 0 ? ref.slice(0, atIdx) : ref;

      // Find the tag separator: the last ":" after the last "/" (or, with
      // no "/" at all, the last ":" in the string). Everything before it is
      // the repository part — this is the only way to tell a tag's colon
      // apart from a registry port's, e.g. "myhost:5000/app/thing:1.2".
      var lastSlash = base.lastIndexOf('/');
      var searchFrom = lastSlash >= 0 ? lastSlash : 0;
      var sepIdx = base.lastIndexOf(':');
      if (sepIdx < searchFrom) sepIdx = -1;
      var repoPart = sepIdx >= 0 ? base.slice(0, sepIdx) : base;

      // The server reads the compose file literally and substitutes no
      // variables at all, so a "${IMAGE}" or "ghcr.io/${OWNER}/app"
      // repository cannot be resolved here — there is no way to confirm the
      // chosen version actually exists before pinning it. A tag-only
      // variable is fine: the repository is still literal, so every check
      // above still means something.
      if (repoPart.indexOf('$') >= 0) {
        return { ok: false, why: 'The image name uses a variable StaXX cannot look up, so there is no way to confirm this version exists. Write the image name out in full to pin it.' };
      }

      // The tag is always kept, even once pinned: docker resolves by digest
      // and ignores the tag, so keeping it costs nothing, lets a person
      // reading the file see which stream this came from, and means getting
      // back out of the pin later is "drop everything from the @" rather
      // than "work out what the tag used to be".
      return { ok: true, ref: base + '@' + digest };
    } catch (e) {
      return { ok: false, why: 'Something went wrong reading that image name. Try again.' };
    }
  }

  /**
   * unpinnedImageRef(ref) -> {ok, ref} or {ok:false, why}
   *
   * The mirror of pinnedImageRef() above: drops everything from the first
   * "@" onward. Unlike pinning, releasing needs nothing looked up — there is
   * no fingerprint to validate and no repository to resolve — so a tag that
   * is a variable (e.g. "ghcr.io/app/thing:${TAG}@sha256:…") is not a reason
   * to refuse here, even though it would be one for pinnedImageRef(). This
   * is deliberate, not an oversight to "fix" into matching its sibling.
   */
  function unpinnedImageRef(ref) {
    try {
      // Only a genuine string is a reference — see the matching comment in
      // pinnedImageRef() above for why coercion is not safe here.
      ref = (typeof ref === 'string' ? ref : '').trim();
      if (ref === '') {
        return { ok: false, why: 'There is no image set on this service yet. Choose an image before releasing its pin.' };
      }

      var atIdx = ref.indexOf('@');
      if (atIdx < 0) {
        return { ok: false, why: 'This service is not pinned to a version, so there is nothing to release.' };
      }

      var base = ref.slice(0, atIdx).trim();
      if (base === '') {
        return { ok: false, why: 'That leaves no image name at all. Fix the image before removing its pin.' };
      }

      return { ok: true, ref: base };
    } catch (e) {
      return { ok: false, why: 'Something went wrong reading that image name. Try again.' };
    }
  }

  /**
   * pinNoteText(existingNote, oldRef) -> string
   *
   * The words the Pinned choice (PLAN_188 part D) adds beside the image
   * line: what it was pinned from, e.g. "was nginx:1.25.3". An existing
   * note is never overwritten — it is kept and this is joined after it —
   * because the note is something the author wrote (rule 2, CLAUDE.md).
   * Pure, so the join can be proved from node rather than eyeballed; see
   * tests/pin_image.js.
   */
  function pinNoteText(existingNote, oldRef) {
    var was = 'was ' + String(oldRef || '').trim();
    var existing = String(existingNote || '').trim();
    return existing ? existing + ' — ' + was : was;
  }

  /**
   * unpinNoteText(existingNote) -> string
   *
   * The mirror of pinNoteText() above: removes exactly the "was <ref>"
   * fragment a Pinned choice added there (rule 2, CLAUDE.md — releasing
   * takes back only what StaXX itself wrote in, never anything an author
   * put beside it). Recognises only the two shapes pinNoteText() can ever
   * produce — the whole note is "was <ref>", or an author's own note has
   * " — was <ref>" joined onto the end of it — and leaves anything else
   * exactly as it stands, since a note this cannot confidently read as its
   * own addition is the author's to keep, not StaXX's to guess at.
   */
  function unpinNoteText(existingNote) {
    var note = String(existingNote || '');
    var m = /^(.*) — was \S+$/.exec(note);
    if (m) return m[1];
    if (/^was \S+$/.test(note)) return '';
    return note;
  }

  /**
   * pinnedRefFromNote(existingNote) -> string
   *
   * The reference a "was <ref>" note (pinNoteText()) names — "nginx:alpine"
   * out of "ops pin — was nginx:alpine" — or '' when the note carries no
   * such fragment. Used only to offer the tag a service was pinned from at
   * the top of the release picker; never trusted for anything the file
   * itself must agree with, since a hand-edited comment could say anything.
   */
  function pinnedRefFromNote(existingNote) {
    var m = /(?:^|— )was (\S+)$/.exec(String(existingNote || ''));
    return m ? m[1] : '';
  }

  /* =====================================================================
   * Exports
   * ===================================================================== */

  var API = {
    parse: parse,
    serialise: serialise,
    servicesMap: servicesMapOf,
    buildForm: buildForm,
    setPart: setPart,
    renameService: renameService,
    addService: addService,
    setValue: setValue,
    setComment: setComment,
    addItem: addItem,
    removeItem: removeItem,
    // PLAN_40: reorders one entry inside a service's list — the model side
    // of dragging a port row. Generic over any list key; only ports wires a
    // handle up to it, because no other list has an order that means
    // anything.
    moveItem: moveItem,
    // PLAN_67 step 1: lays a service's own keys into the house order —
    // the "Tidy this file" pass, service scope only so far. See its own
    // comment for the contract and the refusals.
    tidy: tidy,
    addDeclared: addDeclared,
    declareNetwork: declareNetwork,
    // PLAN_64 phase C: the network row dropdown's mode branch, and its way
    // back — see their own comments for the stash they share.
    setNetworkMode: setNetworkMode,
    restoreNetworkStash: restoreNetworkStash,
    readNetworkStash: readNetworkStash,
    // Shared by both stash writers — see its own comment.
    stashLinesOk: stashLinesOk,
    // PLAN_83: meta-scaffold.js writes a bare "x-unraid:" key the same way
    // addSetting does, and needs the same well-formedness this file already
    // gets internally.
    insertChild: insertChild,
    // The row's sentinel value for "created outside this file" — stacks.js
    // needs the exact same string to build the dropdown option, and a second
    // literal there would be a bug waiting to happen.
    externalChoice: EXTERNAL_CHOICE,
    removeDeclared: removeDeclared,
    renameDeclared: renameDeclared,
    // Phase 3 (PLAN_8) calls this from stacks.js to drop a whole
    // healthcheck/deploy block when its tick box is switched off.
    removeKey: removeKey,
    // PLAN_261: the x-unraid.webhooks list, stack-wide ('') or per service.
    readWebhooks: readWebhooks,
    addWebhook: addWebhook,
    setWebhook: setWebhook,
    removeWebhook: removeWebhook,
    // Phase 4 (PLAN_8): healthcheck.test written back as one canonical line.
    // splitQuoted/parseFlowList are exported because stacks.js's own
    // commandSay() gloss needs the same splitting — see the comment beside
    // splitQuoted() above for why there is only one copy of it now.
    writeTest: writeTest,
    // Phase 5 (PLAN_8): stacks.js calls this directly to add a long-form
    // dependency — condition: service_started written explicitly alongside
    // it, since a bare "name:" is null and compose refuses the file.
    addNested: addNested,
    removePlaceholder: removePlaceholder,
    // PLAN_34 phase 3a: addNested's sibling for a top-level declaration
    // rather than a service.
    addDeclNested: addDeclNested,
    // PLAN_84 phase 1: addNested's sibling for the document root, so the
    // stack-level x-unraid fields (description, category, author,
    // documentation link) have somewhere to be written at all.
    addRootNested: addRootNested,
    // PLAN_84 phase 1: rewrites one existing x-unraid value in place —
    // service-scoped and root-scoped — keeping its line's own comment and
    // position. The ability the "fill in this stack's details" chooser needs
    // and no existing writer had, because these fields are not form fields.
    replaceNested: replaceNested,
    replaceRootNested: replaceRootNested,
    // PLAN_146: appends a note to a scalar's existing line comment (a pasted
    // icon address, once its picture is copied into the stack) instead of
    // replacing it — the address must never simply vanish.
    appendNestedComment: appendNestedComment,
    // PLAN_34 phase 5: turns a service's networks: from a list of names into
    // a map of them, so an entry gains somewhere to hang a fixed or hardware
    // address — see the function's own comment for why it is whole-block.
    promoteNetworksList: promoteNetworksList,
    splitQuoted: splitQuoted,
    parseFlowList: parseFlowList,
    fieldById: fieldById,
    fieldAtLine: fieldAtLine,
    serviceAtLine: serviceAtLine,
    lineAtOffset: lineAtOffset,
    emitScalar: emitScalar,
    splice: splice,
    // Phase 1 (PLAN.md): the Sections panel's byte-for-byte move of a
    // section between the compose file and x-unraid.sections.
    readSections: readSections,
    // Whether a readSections() entry means the section is off — see the
    // docblock above sectionHidden() for why stacks.js must not test the
    // stored shape itself.
    sectionHidden: sectionHidden,
    stashSection: stashSection,
    restoreSection: restoreSection,
    sectionStashOk: sectionStashOk,
    setSectionState: setSectionState,
    // The editor overlay's one-line-at-a-time syntax tokeniser — see the
    // "Syntax highlighting" section above for the carry contract.
    highlight: highlight,
    // The gutter's error/warning check — see the "Linting" section above.
    lint: lint,
    // Turns a path in compose's own complaint ("services.web.pull_policy")
    // into the line it lives on, so a schema error can be marked rather than
    // only mentioned — see lineOfPath() above.
    lineOfPath: lineOfPath,
    // The editor's find/replace bar — see the "Text search" section above.
    searchMatches: searchMatches,
    // The editor's autocomplete and hover help — see the "Key suggestions
    // and descriptions" section above. describeKeyAt is exported as keyAt;
    // the parser's own internal keyAt() is a different function entirely.
    keySuggestions: keySuggestions,
    // PLAN_15 phase 2: valueSuggestions() is keySuggestions()'s mirror image
    // for the value half of a key: value line — see the comment above it.
    valueSuggestions: valueSuggestions,
    keyAt: describeKeyAt,
    keyInfo: keyInfo,
    // The Form pane's field help — see fieldHelp()/helpGaps() above.
    fieldHelp: fieldHelp,
    helpGaps: helpGaps,
    // PLAN_70 stage 1: the connections between services one compose file
    // describes — a shared secret, a shared folder, one part naming another
    // — see the section comment above detectLinks() for what it reads.
    detectLinks: detectLinks,
    // PLAN_70 stage 3: reading, matching and writing a person's own
    // confirm/reject click into x-unraid.links — see the section comment
    // above readLinks() for the shape and setLinkState() for the refusals.
    readLinks: readLinks,
    linkState: linkState,
    staleLinks: staleLinks,
    setLinkState: setLinkState,
    // PLAN_70 stage 4: the propagation offer's own two lookups — every
    // CONFIRMED partner of one endpoint, and the live field one endpoint
    // names — see the comments above confirmedPartners() and
    // fieldForEndpoint() for why both are named by service plus setting
    // rather than by file position.
    confirmedPartners: confirmedPartners,
    fieldForEndpoint: fieldForEndpoint,
    // Whether a value reads a variable from outside the file. Exported for
    // propagation's own refusal (linkQualifiesAsSecret() above keeps such a
    // pair from ever being offered, but a pair confirmed while both held
    // plain values can still have one side hand-edited into a pointer
    // afterwards, and overwriting that is the harm).
    interpolates: interpolates,
    escapeDollars: escapeDollars,
    hashNeedsEscaping: hashNeedsEscaping,
    // PLAN_70 stage 5: the two pure decisions behind the cross-stack lookup
    // — see the section comment above crossLooksLikeAddress() for why they
    // live here rather than in stacks.js.
    crossLooksLikeAddress: crossLooksLikeAddress,
    crossReachableCandidates: crossReachableCandidates,
    crossOwnSlots: crossOwnSlots,
    // Every host-side path of a volume mount — see the "Host paths" section
    // above. Used to check the folder actually exists on the server.
    hostPaths: hostPaths,
    // Every named-volume reference the same list makes — PLAN_78's removal
    // dialog, which has to say which of a stack's mounts are folders left on
    // the server and which are volumes only Docker's own clean-up removes.
    namedVolumes: namedVolumes,
    // Every published host-side port under services -> ports:, its sibling
    // just below the same section. Used to check the port is not already
    // taken by another container.
    hostPorts: hostPorts,
    // Every container_name: a service declares — the clash check's proof
    // that a nameless-project container is still this stack's own; see the
    // comment above containerNames() for why the docker-name fallback alone
    // is not enough.
    containerNames: containerNames,
    // Every service/network/volume/secret/config/profile name the file
    // itself declares — see the "The file's own names" section above.
    fileNames: fileNames,
    // The one rule for offering a name from the file's own namespaces,
    // shared with stacks.js's fromChoice()/serviceModeOptions() — see the
    // comment above it.
    refNames: refNames,
    // Every file the compose file expects to find beside it in the stack's
    // own folder — see the "File references" section above.
    fileRefs: fileRefs,
    // Every ${NAME}/$NAME placeholder, so the editor can flag one nothing
    // will ever fill in — see the "Variable references" section above.
    varRefs: varRefs,
    // PLAN_76/98: the span-based redactor Sanitise and export both use, the
    // matching line-by-line .env rewriter, and the lookup from a sensitive
    // setting to the .env entry it reads — see the section comment above
    // redactText() for what each one promises.
    redactText: redactText,
    redactEnv: redactEnv,
    secretEnvNames: secretEnvNames,
    // PLAN_198 — the one rule for reading a ".env" line's name and value
    // (an optional leading "export " is part of the syntax, not the
    // name), shared with merge-write.js's own readEnvText() so a merge
    // reads a settings file the same way redactEnv() above already does.
    // No 'g' flag, so sharing the one RegExp object is safe.
    envLineRe: ENV_LINE_RE,
    // PLAN_15 phase 1: the dropdown value lists moved out of stacks.js's
    // CHOICES table — see the comment above VOCAB for what stayed behind.
    vocab: vocab,
    // Turns an image reference plus a fingerprint into the reference that
    // pins it — see its own comment above for the rule and why it exists
    // here rather than in the front end.
    pinnedImageRef: pinnedImageRef,
    unpinnedImageRef: unpinnedImageRef,
    pinNoteText: pinNoteText,
    unpinNoteText: unpinNoteText,
    pinnedRefFromNote: pinnedRefFromNote,
    // PLAN_104: the commented `# ports:` note a macvlan/ipvlan service
    // carries instead of a live ports: block — see the section comment
    // above findPortsNote() for the shape and why this is line-based.
    portsNote: portsNote,
    setPortsNote: setPortsNote,
    commentOutPorts: commentOutPorts,
    restorePorts: restorePorts,
    // PLAN_198 item 7 — merge-write.js's own computeBlocks() (the same
    // idea, a key's own lead comment plus its trailing gap travelling as
    // one block) is built on this rather than keeping a second, hand-
    // classified copy of it.
    buildSpans: buildSpans
  };

  if (typeof window !== 'undefined') window.StaxxYaml = API;
  // Node has no window. The round-trip harness under tests/ requires this file
  // directly, and that harness is the only automated test this layer can have.
  if (typeof module !== 'undefined' && module.exports) module.exports = API;
})();
