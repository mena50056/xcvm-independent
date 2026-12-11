"""Extract operator field explanations, without source references, for the panel.

The exported JSON is protected application data. It must only be attached after
the panel's settings/cache authorization and must not be served as a public asset.
"""
from __future__ import annotations

from dataclasses import dataclass, field
from html.parser import HTMLParser
from pathlib import Path
import re


@dataclass
class _Node:
    tag: str
    attrs: dict[str, str]
    children: list = field(default_factory=list)
    parent: "_Node | None" = None

    def has_class(self, name):
        return name in self.attrs.get("class", "").split()

    def descendants(self, tag=None, css_class=None):
        for child in self.children:
            if not isinstance(child, _Node):
                continue
            if (tag is None or child.tag == tag) and (css_class is None or child.has_class(css_class)):
                yield child
            yield from child.descendants(tag, css_class)


class _GuideParser(HTMLParser):
    VOID = {"area", "base", "br", "col", "embed", "hr", "img", "input", "link", "meta", "param", "source", "track", "wbr"}

    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.root = _Node("root", {})
        self.stack = [self.root]

    def handle_starttag(self, tag, attrs):
        node = _Node(tag, dict(attrs), parent=self.stack[-1])
        self.stack[-1].children.append(node)
        if tag not in self.VOID:
            self.stack.append(node)

    def handle_startendtag(self, tag, attrs):
        self.handle_starttag(tag, attrs)
        if tag not in self.VOID:
            self.handle_endtag(tag)

    def handle_endtag(self, tag):
        for index in range(len(self.stack) - 1, 0, -1):
            if self.stack[index].tag == tag:
                del self.stack[index:]
                return

    def handle_data(self, data):
        if not any(n.tag in {"style", "script"} for n in self.stack):
            self.stack[-1].children.append(data)


def _text(node):
    """Plain text only; omit references entirely, including their link captions."""
    if isinstance(node, str):
        return node
    if node.tag in {"script", "style", "a"} or node.has_class("sources"):
        return ""
    return " ".join(_text(child) for child in node.children)


def _clean(value):
    return re.sub(r"\s+", " ", value).strip(" \t\r\n·")


def _first(node, tag=None, css_class=None):
    return next(node.descendants(tag, css_class), None)


def _ancestors(node):
    while node.parent:
        node = node.parent
        yield node


def _article(node):
    technical = _first(node, "p", "technical")
    code = _first(technical, "code") if technical else None
    title = _first(node, "h3")
    if code is None or title is None:
        raise ValueError("A settings article is missing its technical name or Arabic title")
    key, label = _clean(_text(code)), _clean(_text(title))
    state = _first(node, css_class="state")
    parts = ["الحالة: " + _clean(_text(state))] if state else []
    for child in node.children:
        if not isinstance(child, _Node):
            continue
        if child.tag == "p" and not child.has_class("technical"):
            parts.append(_clean(_text(child)))
        elif child.tag == "div" and child.has_class("values"):
            for box in child.children:
                if isinstance(box, _Node):
                    parts.append(_clean(_text(box)))
    if not key or not label or not all(parts):
        raise ValueError("Empty settings explanation")
    return key, {"name": key + " · " + label, "description": " | ".join(parts)}


def _genre(node):
    cells = [n for n in node.children if isinstance(n, _Node) and n.tag == "td"]
    if len(cells) != 4:
        raise ValueError("A genre mapping needs four explanatory cells")
    code = _first(cells[0], "code")
    title = _first(cells[0], "b")
    subtype = _first(cells[0], "small")
    if code is None or title is None or subtype is None:
        raise ValueError("A genre mapping is missing its technical name or label")
    key = _clean(_text(code))
    label = _clean(_text(title)) + " · " + _clean(_text(subtype))
    parts = ["الحالة: مشروط بإعداد أو خدمة", _clean(_text(cells[1])),
             "الافتراضي: " + _clean(_text(cells[2])), "المقترح: " + _clean(_text(cells[3])),
             "السبب ومتى تغيّره: لا تفرض ربط الأنواع حتى تنظم مكتبتك وتحدد التصنيف أو الباقة المقصودة.",
             "يعتمد على: تصنيف أو باقة محلية موجودة لنوع المحتوى؛ لا تنسخ أرقام تصنيفات من سيرفر آخر. الربط لا يغيّر مكتبة النسخ الخارجي تلقائيًا."]
    return key, {"name": key + " · " + label, "description": " | ".join(parts)}


def settings_fields(root):
    """Return reviewed Settings fields and the separate four-field cache appendix."""
    parser = _GuideParser()
    parser.feed((Path(root) / "docs/settings-guide-ar.html").read_text(encoding="utf-8"))
    parser.close()
    result = {"settings": [], "cache": []}
    seen = set()
    for node in parser.root.descendants():
        if node.tag == "article" and node.has_class("setting"):
            key, item = _article(node)
            group = "cache" if node.attrs.get("data-section") == "cache-related" else "settings"
        elif (node.tag == "tr" and node.has_class("searchable")
              and any(n.tag == "table" and n.has_class("genre-table") for n in _ancestors(node))):
            key, item = _genre(node)
            group = "settings"
        else:
            continue
        if key in seen:
            raise ValueError("Duplicate settings technical name: " + key)
        seen.add(key)
        result[group].append(item)
    if not result["settings"] or not result["cache"]:
        raise ValueError("The settings reader did not find both reviewed field groups")
    return result
