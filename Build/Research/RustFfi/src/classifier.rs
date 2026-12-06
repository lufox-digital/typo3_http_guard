// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: 2026 Lufox Digital GmbH

//! Address classification with the observable semantics of the PHP
//! `AddressClassifier` and `Cidr::address()`.
//!
//! The rule tables are supplied by the caller; this module embeds no corpus.

#![forbid(unsafe_code)]

use std::net::Ipv6Addr;
use std::str::FromStr;

/// Class identifier of an address that matched no rule and is public.
pub const CLASS_ORDINARY_GLOBAL_UNICAST: u32 = 0;
/// Class identifier of an IPv6 address outside every allocated prefix.
pub const CLASS_UNALLOCATED_OR_NON_GLOBAL_IPV6: u32 = 1;
/// First identifier a caller may assign to a class of the rule corpus.
pub const FIRST_CORPUS_CLASS_ID: u32 = 2;
/// Last identifier a caller may assign: the batch record has two bytes for it.
pub const MAX_CLASS_ID: u32 = 0xFFFF;
/// Upper bound for the rules of one table; the corpus has fewer than 100.
pub const MAX_RULES: usize = 4096;
/// Capacity of [`CanonicalText`]. The longest canonical text, eight groups of
/// four hexadecimal digits with seven colons, has 39 bytes.
pub const MAX_TEXT: usize = 45;

const IPV4_MAPPED_PREFIX: [u8; 12] = [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0xFF, 0xFF];

/// A normalized address. IPv4-mapped IPv6 is always held as IPv4.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Address {
    V4([u8; 4]),
    V6([u8; 16]),
}

/// The five values of the PHP `AddressClassification`, without the text.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Classification {
    pub class_id: u32,
    pub family: u8,
    pub is_public: bool,
    pub endpoint_exceptable: bool,
    pub hard_denied: bool,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum ClassifierError {
    /// A rule or packed address has an unsupported shape.
    InvalidArgument,
    /// Address text that the PHP kernel rejects with `invalid_target`.
    InvalidTarget,
    /// Rules were added after sealing, or a lookup ran before sealing.
    State,
}

#[derive(Debug, Clone, Copy)]
struct Rule {
    prefix: u8,
    network: [u8; 16],
    length: u8,
    class_id: u32,
    endpoint_exceptable: bool,
}

impl Rule {
    fn new(
        network: &[u8],
        prefix: u32,
        class_id: u32,
        endpoint_exceptable: bool,
    ) -> Result<Self, ClassifierError> {
        let length = network.len();
        if length != 4 && length != 16 {
            return Err(ClassifierError::InvalidArgument);
        }
        let prefix = u8::try_from(prefix).map_err(|_| ClassifierError::InvalidArgument)?;
        if usize::from(prefix) > length * 8 || !host_bits_clear(network, prefix) {
            return Err(ClassifierError::InvalidArgument);
        }
        // Addresses in ::ffff:0:0/96 are looked up as IPv4. A 16-byte network
        // inside that prefix could never match and is refused, so that the
        // caller learns that its rule would have no effect.
        if length == 16 && prefix >= 96 && network.starts_with(&IPV4_MAPPED_PREFIX) {
            return Err(ClassifierError::InvalidArgument);
        }
        let mut stored = [0u8; 16];
        for (target, source) in stored.iter_mut().zip(network) {
            *target = *source;
        }
        let length = u8::try_from(length).map_err(|_| ClassifierError::InvalidArgument)?;
        Ok(Self {
            prefix,
            network: stored,
            length,
            class_id,
            endpoint_exceptable,
        })
    }

    fn covers(&self, address: &[u8]) -> bool {
        if address.len() != usize::from(self.length) {
            return false;
        }
        let full = usize::from(self.prefix / 8);
        let partial = self.prefix % 8;
        match (self.network.get(..full), address.get(..full)) {
            (Some(network), Some(candidate)) if network == candidate => {}
            _ => return false,
        }
        if partial == 0 {
            return true;
        }
        match (self.network.get(full), address.get(full)) {
            (Some(network), Some(candidate)) => {
                (network ^ candidate) & (0xFFu8 << (8 - partial)) == 0
            }
            _ => false,
        }
    }
}

fn host_bits_clear(network: &[u8], prefix: u8) -> bool {
    let full = usize::from(prefix / 8);
    let partial = prefix % 8;
    network.iter().enumerate().all(|(index, byte)| {
        let network_bits: u8 = if index < full {
            0xFF
        } else if index == full && partial != 0 {
            0xFFu8 << (8 - partial)
        } else {
            0
        };
        byte & !network_bits == 0
    })
}

/// Longest-prefix tables for both families and the allocated IPv6 prefixes.
#[derive(Debug, Default)]
pub struct Classifier {
    ipv4: Vec<Rule>,
    ipv6: Vec<Rule>,
    allocated: Vec<Rule>,
    sealed: bool,
}

impl Classifier {
    /// Adds a rule. A later rule for the same network replaces the earlier
    /// one, as the PHP table keyed by prefix and network does.
    pub fn add_rule(
        &mut self,
        network: &[u8],
        prefix: u32,
        class_id: u32,
        endpoint_exceptable: bool,
    ) -> Result<(), ClassifierError> {
        if self.sealed {
            return Err(ClassifierError::State);
        }
        if !(FIRST_CORPUS_CLASS_ID..=MAX_CLASS_ID).contains(&class_id) {
            return Err(ClassifierError::InvalidArgument);
        }
        let rule = Rule::new(network, prefix, class_id, endpoint_exceptable)?;
        let table = if rule.length == 4 {
            &mut self.ipv4
        } else {
            &mut self.ipv6
        };
        Self::insert(table, rule)
    }

    /// Adds an allocated global-unicast IPv6 prefix.
    pub fn add_allocated(&mut self, network: &[u8], prefix: u32) -> Result<(), ClassifierError> {
        if self.sealed {
            return Err(ClassifierError::State);
        }
        if network.len() != 16 {
            return Err(ClassifierError::InvalidArgument);
        }
        let rule = Rule::new(network, prefix, FIRST_CORPUS_CLASS_ID, true)?;
        Self::insert(&mut self.allocated, rule)
    }

    fn insert(table: &mut Vec<Rule>, rule: Rule) -> Result<(), ClassifierError> {
        if let Some(existing) = table
            .iter_mut()
            .find(|candidate| candidate.prefix == rule.prefix && candidate.network == rule.network)
        {
            *existing = rule;
            return Ok(());
        }
        if table.len() >= MAX_RULES {
            return Err(ClassifierError::InvalidArgument);
        }
        table.push(rule);
        Ok(())
    }

    /// Orders the tables by descending prefix length and freezes them.
    pub fn seal(&mut self) -> Result<(), ClassifierError> {
        if self.sealed {
            return Err(ClassifierError::State);
        }
        for table in [&mut self.ipv4, &mut self.ipv6] {
            table.sort_by_key(|rule| std::cmp::Reverse(rule.prefix));
        }
        self.sealed = true;
        Ok(())
    }

    /// Classifies a normalized address by its longest matching rule.
    pub fn classify(&self, address: &Address) -> Result<Classification, ClassifierError> {
        if !self.sealed {
            return Err(ClassifierError::State);
        }
        let (bytes, table, family): (&[u8], &[Rule], u8) = match address {
            Address::V4(bytes) => (bytes, &self.ipv4, 4),
            Address::V6(bytes) => (bytes, &self.ipv6, 6),
        };
        if let Some(rule) = table.iter().find(|rule| rule.covers(bytes)) {
            return Ok(Classification {
                class_id: rule.class_id,
                family,
                is_public: false,
                endpoint_exceptable: rule.endpoint_exceptable,
                hard_denied: !rule.endpoint_exceptable,
            });
        }
        if family == 6 && !self.allocated.iter().any(|rule| rule.covers(bytes)) {
            return Ok(Classification {
                class_id: CLASS_UNALLOCATED_OR_NON_GLOBAL_IPV6,
                family,
                is_public: false,
                endpoint_exceptable: false,
                hard_denied: true,
            });
        }
        Ok(Classification {
            class_id: CLASS_ORDINARY_GLOBAL_UNICAST,
            family,
            is_public: true,
            endpoint_exceptable: true,
            hard_denied: false,
        })
    }
}

impl Address {
    /// Normalizes packed bytes; IPv4-mapped IPv6 becomes IPv4.
    pub fn from_packed(bytes: &[u8]) -> Result<Self, ClassifierError> {
        if let Ok(octets) = <[u8; 4]>::try_from(bytes) {
            return Ok(Self::V4(octets));
        }
        let octets = <[u8; 16]>::try_from(bytes).map_err(|_| ClassifierError::InvalidArgument)?;
        Ok(Self::from_ipv6(octets))
    }

    fn from_ipv6(octets: [u8; 16]) -> Self {
        match octets.split_at(12) {
            (prefix, tail) if prefix == IPV4_MAPPED_PREFIX => match <[u8; 4]>::try_from(tail) {
                Ok(embedded) => Self::V4(embedded),
                Err(_) => Self::V6(octets),
            },
            _ => Self::V6(octets),
        }
    }

    /// Parses address text with the acceptance rules of `Cidr::address()`:
    /// only hexadecimal digits, colons and dots; IPv4 strictly dotted
    /// decimal without leading zeros; IPv6 as the platform parser accepts it.
    pub fn parse(text: &[u8]) -> Result<Self, ClassifierError> {
        if text.is_empty()
            || !text
                .iter()
                .all(|byte| byte.is_ascii_hexdigit() || *byte == b':' || *byte == b'.')
        {
            return Err(ClassifierError::InvalidTarget);
        }
        if !text.contains(&b':') {
            return parse_ipv4(text)
                .map(Self::V4)
                .ok_or(ClassifierError::InvalidTarget);
        }
        let text = std::str::from_utf8(text).map_err(|_| ClassifierError::InvalidTarget)?;
        let parsed = Ipv6Addr::from_str(text).map_err(|_| ClassifierError::InvalidTarget)?;
        Ok(Self::from_ipv6(parsed.octets()))
    }

    /// Writes the canonical text of the PHP kernel: dotted decimal IPv4, and
    /// lower-case hexadecimal IPv6 with the first longest zero run of at
    /// least two groups compressed. No IPv6 text contains a dot.
    pub fn canonical(&self) -> CanonicalText {
        let mut text = CanonicalText::default();
        match self {
            Self::V4(octets) => {
                for (index, octet) in octets.iter().enumerate() {
                    if index > 0 {
                        text.push(b'.');
                    }
                    text.push_decimal(*octet);
                }
            }
            Self::V6(octets) => {
                let mut words = [0u16; 8];
                for (word, pair) in words.iter_mut().zip(octets.chunks_exact(2)) {
                    if let Ok(pair) = <[u8; 2]>::try_from(pair) {
                        *word = u16::from_be_bytes(pair);
                    }
                }
                let (start, length) = longest_zero_run(&words);
                if length < 2 {
                    text.push_groups(&words);
                } else {
                    let (head, rest) = words.split_at(start);
                    text.push_groups(head);
                    text.push(b':');
                    text.push(b':');
                    text.push_groups(rest.get(length..).unwrap_or(&[]));
                }
            }
        }
        text
    }
}

fn longest_zero_run(words: &[u16; 8]) -> (usize, usize) {
    let mut best = (0usize, 0usize);
    let mut index = 0usize;
    while index < words.len() {
        if words.get(index) != Some(&0) {
            index += 1;
            continue;
        }
        let start = index;
        while words.get(index) == Some(&0) {
            index += 1;
        }
        if index - start > best.1 {
            best = (start, index - start);
        }
    }
    best
}

fn parse_ipv4(text: &[u8]) -> Option<[u8; 4]> {
    let mut octets = [0u8; 4];
    let mut parts = text.split(|byte| *byte == b'.');
    for octet in &mut octets {
        let part = parts.next()?;
        if part.is_empty() || part.len() > 3 || (part.len() > 1 && part.first() == Some(&b'0')) {
            return None;
        }
        let mut value: u16 = 0;
        for digit in part {
            if !digit.is_ascii_digit() {
                return None;
            }
            value = value * 10 + u16::from(digit - b'0');
        }
        *octet = u8::try_from(value).ok()?;
    }
    if parts.next().is_some() {
        return None;
    }
    Some(octets)
}

/// Fixed-size text buffer. Canonical address text never exceeds it; a byte
/// that does not fit is not stored and makes the text incomplete.
#[derive(Debug, Clone, Copy)]
pub struct CanonicalText {
    bytes: [u8; MAX_TEXT],
    length: usize,
    complete: bool,
}

impl Default for CanonicalText {
    fn default() -> Self {
        Self {
            bytes: [0; MAX_TEXT],
            length: 0,
            complete: true,
        }
    }
}

impl CanonicalText {
    pub fn as_bytes(&self) -> &[u8] {
        self.bytes.get(..self.length).unwrap_or(&[])
    }

    /// False when more bytes were written than the buffer holds.
    pub fn is_complete(&self) -> bool {
        self.complete
    }

    fn push(&mut self, byte: u8) {
        match self.bytes.get_mut(self.length) {
            Some(slot) => {
                *slot = byte;
                self.length += 1;
            }
            None => self.complete = false,
        }
    }

    fn push_decimal(&mut self, value: u8) {
        if value >= 100 {
            self.push(b'0' + value / 100);
        }
        if value >= 10 {
            self.push(b'0' + (value / 10) % 10);
        }
        self.push(b'0' + value % 10);
    }

    fn push_groups(&mut self, words: &[u16]) {
        for (index, word) in words.iter().enumerate() {
            if index > 0 {
                self.push(b':');
            }
            let mut started = false;
            for shift in [12u32, 8, 4, 0] {
                let nibble = u32::from((word >> shift) & 0xF);
                if nibble != 0 || started || shift == 0 {
                    started = true;
                    if let Some(digit) =
                        char::from_digit(nibble, 16).and_then(|digit| u8::try_from(digit).ok())
                    {
                        self.push(digit);
                    }
                }
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn classifier() -> Classifier {
        let mut classifier = Classifier::default();
        classifier.add_rule(&[10, 0, 0, 0], 8, 2, true).unwrap();
        classifier.add_rule(&[10, 1, 0, 0], 16, 3, false).unwrap();
        classifier
            .add_rule(
                &[0xFD, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0],
                8,
                4,
                true,
            )
            .unwrap();
        classifier
            .add_allocated(&[0x20, 0x01, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0], 23)
            .unwrap();
        classifier.seal().unwrap();
        classifier
    }

    #[test]
    fn longest_prefix_wins_and_mapped_ipv6_uses_ipv4_rules() {
        let classifier = classifier();
        let address = Address::parse(b"10.1.2.3").unwrap();
        assert_eq!(classifier.classify(&address).unwrap().class_id, 3);
        let mapped = Address::parse(b"::ffff:10.2.3.4").unwrap();
        assert_eq!(mapped, Address::V4([10, 2, 3, 4]));
        assert_eq!(classifier.classify(&mapped).unwrap().class_id, 2);
        let public = classifier
            .classify(&Address::parse(b"93.184.216.34").unwrap())
            .unwrap();
        assert!(public.is_public && public.class_id == CLASS_ORDINARY_GLOBAL_UNICAST);
    }

    #[test]
    fn packed_ipv4_mapped_ipv6_is_classified_as_ipv4() {
        let classifier = classifier();
        let mut packed = [0u8; 16];
        packed[10] = 0xFF;
        packed[11] = 0xFF;
        packed[12..].copy_from_slice(&[10, 1, 2, 3]);
        let mapped = Address::from_packed(&packed).unwrap();
        assert_eq!(mapped, Address::V4([10, 1, 2, 3]));
        assert_eq!(mapped.canonical().as_bytes(), b"10.1.2.3");
        let classification = classifier.classify(&mapped).unwrap();
        assert_eq!((classification.class_id, classification.family), (3, 4));
        // One bit outside the mapped prefix makes it an IPv6 address.
        packed[9] = 1;
        assert_eq!(Address::from_packed(&packed).unwrap(), Address::V6(packed));
        assert_eq!(
            Address::from_packed(&[10, 1, 2, 3]).unwrap(),
            Address::V4([10, 1, 2, 3])
        );
        assert_eq!(
            Address::from_packed(&[0u8; 5]),
            Err(ClassifierError::InvalidArgument)
        );
    }

    #[test]
    fn a_rule_inside_the_ipv4_mapped_prefix_is_refused() {
        // ::ffff:10.0.0.0/104. Addresses in ::ffff:0:0/96 are looked up as
        // IPv4, so a 16-byte rule inside that prefix could never match.
        let mut network = [0u8; 16];
        network[10] = 0xFF;
        network[11] = 0xFF;
        let mut classifier = Classifier::default();
        assert_eq!(
            classifier.add_rule(&network, 96, 2, false),
            Err(ClassifierError::InvalidArgument)
        );
        assert_eq!(
            classifier.add_allocated(&network, 96),
            Err(ClassifierError::InvalidArgument)
        );
        network[12] = 10;
        assert_eq!(
            classifier.add_rule(&network, 104, 2, false),
            Err(ClassifierError::InvalidArgument)
        );
        // A shorter prefix that merely contains the mapped block still
        // matches the IPv6 addresses around it.
        assert_eq!(classifier.add_rule(&[0u8; 16], 8, 2, false), Ok(()));
        assert_eq!(classifier.add_rule(&[10, 0, 0, 0], 8, 3, false), Ok(()));
        classifier.seal().unwrap();
        let mapped = Address::parse(b"::ffff:10.1.2.3").unwrap();
        assert_eq!(classifier.classify(&mapped).unwrap().class_id, 3);
    }

    #[test]
    fn class_identifiers_fit_the_batch_record() {
        let mut classifier = Classifier::default();
        for class_id in [65_536, u32::MAX] {
            assert_eq!(
                classifier.add_rule(&[10, 0, 0, 0], 8, class_id, true),
                Err(ClassifierError::InvalidArgument)
            );
        }
        assert_eq!(classifier.add_rule(&[10, 0, 0, 0], 8, 65_535, true), Ok(()));
    }

    #[test]
    fn ipv6_must_be_allocated_to_be_public() {
        let classifier = classifier();
        let allocated = classifier
            .classify(&Address::parse(b"2001:0:1::1").unwrap())
            .unwrap();
        assert!(allocated.is_public);
        let gap = classifier
            .classify(&Address::parse(b"3fff::1").unwrap())
            .unwrap();
        assert_eq!(gap.class_id, CLASS_UNALLOCATED_OR_NON_GLOBAL_IPV6);
        assert!(gap.hard_denied && !gap.is_public);
    }

    #[test]
    fn text_is_strict_and_canonical() {
        for invalid in [
            &b""[..],
            b"1.2.3",
            b"01.2.3.4",
            b"1.2.3.256",
            b"1.2.3.4.5",
            b"g::1",
            b"1:2",
            b"::1%eth0",
            b" ::1",
        ] {
            assert_eq!(
                Address::parse(invalid),
                Err(ClassifierError::InvalidTarget),
                "{invalid:?}"
            );
        }
        for (input, expected) in [
            (&b"::"[..], &b"::"[..]),
            (b"::1", b"::1"),
            (b"::2", b"::2"),
            (b"::1.2.3.4", b"::102:304"),
            (b"2001:DB8:0:0:1:0:0:1", b"2001:db8::1:0:0:1"),
            (b"1:0:0:2:0:0:0:3", b"1:0:0:2::3"),
            (b"1:0:2:0:3:0:4:0", b"1:0:2:0:3:0:4:0"),
            (b"::ffff:192.0.2.1", b"192.0.2.1"),
            (b"192.0.2.1", b"192.0.2.1"),
        ] {
            assert_eq!(
                Address::parse(input).unwrap().canonical().as_bytes(),
                expected,
                "{input:?}"
            );
        }
    }

    /// PHP refuses every byte from 0x80 up (`Cidr::address()` accepts only
    /// hexadecimal digits, colons and dots). A parser that dropped such bytes
    /// or mapped look-alike characters to ASCII would classify these texts.
    #[test]
    fn non_ascii_text_is_refused() {
        for invalid in [
            &b"93.184.216.34\xC2\xA0"[..],
            b"\xC2\xA093.184.216.34",
            b"2606:2800:220:1:248:1893:25c8:1946\xE3\x80\x80",
            b"\xEF\xBB\xBF8.8.8.8",
            b"\xEF\xBC\x91\xEF\xBC\x92\xEF\xBC\x97.0.0.1",
            b"169\xE3\x80\x82254\xE3\x80\x82169\xE3\x80\x82254",
            b"::\xEF\xBC\x91",
            b"\xFF",
            b"10.0.0.1\xFF",
            b"\xA01.2.3.4",
            b"fe80::1\x80",
        ] {
            assert_eq!(
                Address::parse(invalid),
                Err(ClassifierError::InvalidTarget),
                "{invalid:?}"
            );
        }
    }

    #[test]
    fn canonical_text_reports_bytes_that_do_not_fit() {
        let longest = Address::V6([0xFF; 16]).canonical();
        assert!(longest.is_complete());
        assert_eq!(longest.as_bytes().len(), 39);
        let mut text = CanonicalText::default();
        for _ in 0..MAX_TEXT {
            text.push(b'f');
        }
        assert!(text.is_complete());
        text.push(b'f');
        assert!(!text.is_complete());
        assert_eq!(text.as_bytes().len(), MAX_TEXT);
    }

    #[test]
    fn rules_are_validated_and_frozen() {
        let mut classifier = Classifier::default();
        assert_eq!(
            classifier.add_rule(&[10, 0, 0, 1], 8, 2, true),
            Err(ClassifierError::InvalidArgument)
        );
        assert_eq!(
            classifier.add_rule(&[10, 0, 0, 0], 33, 2, true),
            Err(ClassifierError::InvalidArgument)
        );
        assert_eq!(
            classifier.add_rule(&[10, 0, 0], 8, 2, true),
            Err(ClassifierError::InvalidArgument)
        );
        assert_eq!(
            classifier.add_rule(&[10, 0, 0, 0], 8, 1, true),
            Err(ClassifierError::InvalidArgument)
        );
        assert_eq!(
            classifier.classify(&Address::V4([10, 0, 0, 1])),
            Err(ClassifierError::State)
        );
        classifier.seal().unwrap();
        assert_eq!(
            classifier.add_rule(&[10, 0, 0, 0], 8, 2, true),
            Err(ClassifierError::State)
        );
    }
}
