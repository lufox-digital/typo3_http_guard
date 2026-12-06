// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: 2026 Lufox Digital GmbH

//! Grouping of newline-separated records, as a stand-in for bulk analysis of
//! decision events. The standard SipHash map is kept on purpose: record
//! content can be influenced from outside.

#![forbid(unsafe_code)]

use std::collections::HashMap;

#[derive(Debug, PartialEq, Eq)]
pub struct Summary {
    pub records: u64,
    pub distinct: u64,
    /// The most frequent records as `count<TAB>record<LF>`, ordered by
    /// descending count and then ascending bytes.
    pub top: Vec<u8>,
}

/// Counts identical non-empty lines and reports the `top` most frequent.
pub fn aggregate(input: &[u8], top: usize) -> Summary {
    let mut counts: HashMap<&[u8], u64> = HashMap::new();
    let mut records: u64 = 0;
    for line in input.split(|byte| *byte == b'\n') {
        if line.is_empty() {
            continue;
        }
        records += 1;
        *counts.entry(line).or_insert(0) += 1;
    }
    let mut entries: Vec<(&[u8], u64)> = counts.into_iter().collect();
    entries.sort_unstable_by(|left, right| right.1.cmp(&left.1).then_with(|| left.0.cmp(right.0)));
    let mut report = Vec::new();
    for (record, count) in entries.iter().take(top) {
        report.extend_from_slice(count.to_string().as_bytes());
        report.push(b'\t');
        report.extend_from_slice(record);
        report.push(b'\n');
    }
    Summary {
        records,
        distinct: u64::try_from(entries.len()).unwrap_or(u64::MAX),
        top: report,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn counts_and_orders_records() {
        let summary = aggregate(b"b\na\n\nb\nc\na\nb\n", 2);
        assert_eq!(summary.records, 6);
        assert_eq!(summary.distinct, 3);
        assert_eq!(summary.top, b"3\tb\n2\ta\n");
    }
}
