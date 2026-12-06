// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: 2026 Lufox Digital GmbH

//! Title, link targets and the amount of visible text of an HTML page.
//!
//! The page is parsed with html5ever, which implements the tokenizer and the
//! tree construction of the WHATWG HTML standard, into a small tree of our
//! own (only what the three results need is kept). The input is read as
//! UTF-8; a broken sequence becomes U+FFFD. Scripting is off, so the content
//! of `noscript` is markup, as for a client that runs no scripts.
//!
//! - `title`: the text of the first `title` element in the HTML namespace,
//!   or `null`.
//! - `links`: the `href` values of all `a` elements in the HTML namespace
//!   that have the attribute, in tree order, as written after character
//!   references are resolved.
//! - `textLength`: the bytes of all text below the first `body` element that
//!   is not inside `script` or `style`, without ASCII whitespace.

use crate::emit::{json_string, Emit, Fail, Out};
use html5ever::interface::tree_builder::{
    ElemName, ElementFlags, NodeOrText, QuirksMode, TreeSink,
};
use html5ever::tendril::{StrTendril, TendrilSink};
use html5ever::tree_builder::TreeBuilderOpts;
use html5ever::{
    local_name, ns, parse_document, Attribute, LocalName, Namespace, ParseOpts, QualName,
};
use std::borrow::Cow;
use std::cell::RefCell;

type Id = usize;

enum Kind {
    Document,
    Element {
        name: QualName,
        href: Option<StrTendril>,
        template: Option<Id>,
        integration_point: bool,
    },
    Text(StrTendril),
    /// Comments, processing instructions and the doctype.
    Other,
}

struct Node {
    parent: Option<Id>,
    previous: Option<Id>,
    next: Option<Id>,
    first_child: Option<Id>,
    last_child: Option<Id>,
    kind: Kind,
}

/// The name of an element, detached from the tree so that the parser can
/// hold it while it changes the tree.
#[derive(Debug)]
struct Name {
    namespace: Namespace,
    local: LocalName,
}

impl ElemName for Name {
    fn ns(&self) -> &Namespace {
        &self.namespace
    }

    fn local_name(&self) -> &LocalName {
        &self.local
    }
}

struct Tree {
    nodes: RefCell<Vec<Node>>,
}

impl Tree {
    fn new() -> Self {
        let document = Node {
            parent: None,
            previous: None,
            next: None,
            first_child: None,
            last_child: None,
            kind: Kind::Document,
        };
        Self {
            nodes: RefCell::new(vec![document]),
        }
    }

    fn create(&self, kind: Kind) -> Id {
        let mut nodes = self.nodes.borrow_mut();
        nodes.push(Node {
            parent: None,
            previous: None,
            next: None,
            first_child: None,
            last_child: None,
            kind,
        });
        nodes.len() - 1
    }

    fn detach(nodes: &mut [Node], id: Id) {
        let (parent, previous, next) = {
            let node = &mut nodes[id];
            (node.parent.take(), node.previous.take(), node.next.take())
        };
        match previous {
            Some(previous) => nodes[previous].next = next,
            None => {
                if let Some(parent) = parent {
                    nodes[parent].first_child = next;
                }
            }
        }
        match next {
            Some(next) => nodes[next].previous = previous,
            None => {
                if let Some(parent) = parent {
                    nodes[parent].last_child = previous;
                }
            }
        }
    }

    fn append_node(nodes: &mut [Node], parent: Id, child: Id) {
        Self::detach(nodes, child);
        let last = nodes[parent].last_child.replace(child);
        nodes[child].parent = Some(parent);
        nodes[child].previous = last;
        match last {
            Some(last) => nodes[last].next = Some(child),
            None => nodes[parent].first_child = Some(child),
        }
    }

    fn insert_before(nodes: &mut [Node], sibling: Id, child: Id) {
        Self::detach(nodes, child);
        let parent = nodes[sibling].parent;
        let previous = nodes[sibling].previous.replace(child);
        nodes[child].parent = parent;
        nodes[child].previous = previous;
        nodes[child].next = Some(sibling);
        match previous {
            Some(previous) => nodes[previous].next = Some(child),
            None => {
                if let Some(parent) = parent {
                    nodes[parent].first_child = Some(child);
                }
            }
        }
    }

    /// Adds text to `neighbour` when that is a text node; adjacent text
    /// always ends up in one node.
    fn merge_text(nodes: &mut [Node], neighbour: Option<Id>, text: &StrTendril) -> bool {
        if let Some(Kind::Text(existing)) = neighbour.map(|id| &mut nodes[id].kind) {
            existing.push_tendril(text);
            return true;
        }
        false
    }
}

impl TreeSink for Tree {
    type Handle = Id;
    type Output = Vec<Node>;
    type ElemName<'a>
        = Name
    where
        Self: 'a;

    fn finish(self) -> Vec<Node> {
        self.nodes.into_inner()
    }

    fn parse_error(&self, _message: Cow<'static, str>) {}

    fn get_document(&self) -> Id {
        0
    }

    fn elem_name<'a>(&'a self, target: &'a Id) -> Name {
        match &self.nodes.borrow()[*target].kind {
            Kind::Element { name, .. } => Name {
                namespace: name.ns.clone(),
                local: name.local.clone(),
            },
            // The parser asks for names of elements only; an empty name
            // matches nothing and keeps a mistake here from panicking.
            _ => Name {
                namespace: ns!(),
                local: local_name!(""),
            },
        }
    }

    fn create_element(
        &self,
        name: QualName,
        attributes: Vec<Attribute>,
        flags: ElementFlags,
    ) -> Id {
        let href = if name.ns == ns!(html) && name.local == local_name!("a") {
            attributes
                .into_iter()
                .find(|attribute| {
                    attribute.name.ns == ns!() && attribute.name.local == local_name!("href")
                })
                .map(|attribute| attribute.value)
        } else {
            None
        };
        let template = flags.template.then(|| self.create(Kind::Document));
        self.create(Kind::Element {
            name,
            href,
            template,
            integration_point: flags.mathml_annotation_xml_integration_point,
        })
    }

    fn create_comment(&self, _text: StrTendril) -> Id {
        self.create(Kind::Other)
    }

    fn create_pi(&self, _target: StrTendril, _data: StrTendril) -> Id {
        self.create(Kind::Other)
    }

    fn append(&self, parent: &Id, child: NodeOrText<Id>) {
        let child = match child {
            NodeOrText::AppendNode(node) => node,
            NodeOrText::AppendText(text) => {
                let mut nodes = self.nodes.borrow_mut();
                let last = nodes[*parent].last_child;
                if Self::merge_text(&mut nodes, last, &text) {
                    return;
                }
                drop(nodes);
                self.create(Kind::Text(text))
            }
        };
        Self::append_node(&mut self.nodes.borrow_mut(), *parent, child);
    }

    fn append_before_sibling(&self, sibling: &Id, child: NodeOrText<Id>) {
        let child = match child {
            NodeOrText::AppendNode(node) => node,
            NodeOrText::AppendText(text) => {
                let mut nodes = self.nodes.borrow_mut();
                let previous = nodes[*sibling].previous;
                if Self::merge_text(&mut nodes, previous, &text) {
                    return;
                }
                drop(nodes);
                self.create(Kind::Text(text))
            }
        };
        Self::insert_before(&mut self.nodes.borrow_mut(), *sibling, child);
    }

    fn append_based_on_parent_node(
        &self,
        element: &Id,
        previous_element: &Id,
        child: NodeOrText<Id>,
    ) {
        let has_parent = self.nodes.borrow()[*element].parent.is_some();
        if has_parent {
            self.append_before_sibling(element, child);
        } else {
            self.append(previous_element, child);
        }
    }

    fn append_doctype_to_document(
        &self,
        _name: StrTendril,
        _public_id: StrTendril,
        _system_id: StrTendril,
    ) {
        let doctype = self.create(Kind::Other);
        Self::append_node(&mut self.nodes.borrow_mut(), 0, doctype);
    }

    fn get_template_contents(&self, target: &Id) -> Id {
        match self.nodes.borrow()[*target].kind {
            Kind::Element {
                template: Some(contents),
                ..
            } => contents,
            // Asked for templates only; the element itself is a harmless answer.
            _ => *target,
        }
    }

    fn same_node(&self, first: &Id, second: &Id) -> bool {
        first == second
    }

    fn set_quirks_mode(&self, _mode: QuirksMode) {}

    fn add_attrs_if_missing(&self, target: &Id, attributes: Vec<Attribute>) {
        // Called for repeated `html` and `body` start tags; of all attributes
        // only the `href` of `a` is kept, so only that case is handled.
        if let Kind::Element { name, href, .. } = &mut self.nodes.borrow_mut()[*target].kind {
            if href.is_none() && name.ns == ns!(html) && name.local == local_name!("a") {
                *href = attributes
                    .into_iter()
                    .find(|attribute| {
                        attribute.name.ns == ns!() && attribute.name.local == local_name!("href")
                    })
                    .map(|attribute| attribute.value);
            }
        }
    }

    fn remove_from_parent(&self, target: &Id) {
        Self::detach(&mut self.nodes.borrow_mut(), *target);
    }

    fn reparent_children(&self, node: &Id, new_parent: &Id) {
        let mut nodes = self.nodes.borrow_mut();
        let mut next = nodes[*node].first_child;
        while let Some(child) = next {
            next = nodes[child].next;
            Self::append_node(&mut nodes, *new_parent, child);
        }
    }

    fn is_mathml_annotation_xml_integration_point(&self, handle: &Id) -> bool {
        matches!(
            self.nodes.borrow()[*handle].kind,
            Kind::Element {
                integration_point: true,
                ..
            }
        )
    }
}

/// What the three results need from one walk over the tree.
#[derive(Default)]
struct Found {
    title: Option<String>,
    links: Vec<StrTendril>,
    text_length: u64,
}

fn is_html(name: &QualName, local: &LocalName) -> bool {
    name.ns == ns!(html) && name.local == *local
}

/// Appends the text of all text nodes below `root`.
fn text_content(nodes: &[Node], root: Id, target: &mut String) {
    let mut stack = vec![root];
    while let Some(id) = stack.pop() {
        if let Kind::Text(text) = &nodes[id].kind {
            target.push_str(text);
        }
        let mut child = nodes[id].last_child;
        while let Some(current) = child {
            stack.push(current);
            child = nodes[current].previous;
        }
    }
}

fn walk(nodes: &[Node]) -> Found {
    let mut found = Found::default();
    let mut body: Option<Id> = None;
    // Entries: the node, whether it is below the first body, whether it is
    // inside script or style.
    let mut stack = vec![(0, false, false)];
    while let Some((id, in_body, hidden)) = stack.pop() {
        let mut below_body = in_body;
        let mut below_hidden = hidden;
        match &nodes[id].kind {
            Kind::Element { name, href, .. } => {
                if found.title.is_none() && is_html(name, &local_name!("title")) {
                    let mut title = String::new();
                    text_content(nodes, id, &mut title);
                    found.title = Some(title);
                }
                if let Some(href) = href {
                    found.links.push(href.clone());
                }
                if body.is_none() && is_html(name, &local_name!("body")) {
                    body = Some(id);
                    below_body = true;
                }
                if is_html(name, &local_name!("script")) || is_html(name, &local_name!("style")) {
                    below_hidden = true;
                }
            }
            Kind::Text(text) if in_body && !hidden => {
                found.text_length += text
                    .bytes()
                    .filter(|byte| !matches!(byte, b' ' | b'\t' | b'\n' | b'\r' | 0x0C))
                    .count() as u64;
            }
            _ => {}
        }
        let mut child = nodes[id].last_child;
        while let Some(current) = child {
            stack.push((current, below_body, below_hidden));
            child = nodes[current].previous;
        }
    }
    found
}

/// Writes `{"title":…,"links":[…],"textLength":…}` to `out`.
pub fn html_extract(html: &[u8], out: &mut Out) -> Result<(), Fail> {
    let options = ParseOpts {
        tree_builder: TreeBuilderOpts {
            scripting_enabled: false,
            ..TreeBuilderOpts::default()
        },
        ..ParseOpts::default()
    };
    let nodes = parse_document(Tree::new(), options).from_utf8().one(html);
    let found = walk(&nodes);
    out.put(b"{\"title\":")?;
    match &found.title {
        Some(title) => json_string(out, title)?,
        None => out.put(b"null")?,
    }
    out.put(b",\"links\":[")?;
    for (index, link) in found.links.iter().enumerate() {
        if index > 0 {
            out.byte(b',')?;
        }
        json_string(out, link)?;
    }
    out.put(b"],\"textLength\":")?;
    out.put(found.text_length.to_string().as_bytes())?;
    out.byte(b'}')
}

#[cfg(test)]
mod tests {
    use super::*;

    fn extract(html: &str) -> String {
        let mut out = Out::new();
        html_extract(html.as_bytes(), &mut out).unwrap();
        String::from_utf8(out.into_bytes()).unwrap()
    }

    #[test]
    fn finds_title_links_and_visible_text() {
        let html = r#"<!DOCTYPE html><html><head><meta charset="utf-8"><title>A &amp; B</title>
<style>p { color: red }</style></head><body><h1>Head</h1>
<p>One <a href="/a?x=1&amp;y=2">link</a> and <a name="anchor">no link</a>.</p>
<script>var hidden = "<a href='/not-a-link'>x</a>";</script>
<A HREF=/b>second</A></body></html>"#;
        assert_eq!(
            extract(html),
            r#"{"title":"A & B","links":["/a?x=1&y=2","/b"],"textLength":27}"#
        );
    }

    #[test]
    fn builds_the_tree_of_the_standard() {
        // Text in a table is moved in front of it, an unclosed paragraph is
        // closed by the next block, and a title in SVG is not the page title.
        let html = "<body><svg><title>drawing</title></svg><table><tr><td>cell</td></tr>stray</table><p>one<div>two</div>";
        assert_eq!(
            extract(html),
            r#"{"title":null,"links":[],"textLength":22}"#
        );
        assert_eq!(extract(""), r#"{"title":null,"links":[],"textLength":0}"#);
        assert_eq!(
            extract("<title>t</title><template><a href=x>in template</a></template><a href=y>z"),
            r#"{"title":"t","links":["y"],"textLength":1}"#
        );
    }

    #[test]
    fn invalid_utf8_becomes_a_replacement_character() {
        let mut out = Out::new();
        html_extract(b"<title>a\xffb</title>", &mut out).unwrap();
        assert_eq!(
            String::from_utf8(out.into_bytes()).unwrap(),
            "{\"title\":\"a\u{fffd}b\",\"links\":[],\"textLength\":0}"
        );
    }
}
