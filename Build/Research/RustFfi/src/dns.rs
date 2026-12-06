// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: 2026 Lufox Digital GmbH

//! Bounded DNS response decoding with the acceptance rules of the PHP
//! `DnsPacketCodec::decode()`.

#![forbid(unsafe_code)]

const HEADER_LENGTH: usize = 12;
const MAX_PACKET_LENGTH: usize = 65535;
const MAX_RECORDS: u32 = 4096;
const MAX_NAME_STEPS: usize = 128;
const MAX_EXPANDED_NAME: usize = 255;

const TYPE_A: u16 = 1;
const TYPE_CNAME: u16 = 5;
const TYPE_AAAA: u16 = 28;
const TYPE_DNAME: u16 = 39;
const CLASS_IN: u16 = 1;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum DnsError {
    /// The PHP codec fails with `resolution_unverified`.
    Unverified,
    /// The PHP codec fails with `resolution_limit`.
    Limit,
}

#[derive(Debug, PartialEq, Eq)]
pub enum Decoded {
    /// The response has the TC flag; the caller repeats the query over TCP.
    Truncated,
    /// Answer-section A, AAAA and CNAME records in wire order.
    ///
    /// Serialized as: record count (u16, big endian), then per record the
    /// type (u8), TTL (u32, big endian), owner length (u8), owner, and either
    /// 4 or 16 address bytes or the target length (u8) and target.
    Records(Vec<u8>),
}

/// Decodes one response for the given transaction ID, question and type.
pub fn decode(
    packet: &[u8],
    id: i64,
    absolute_fqdn: &[u8],
    qtype: i64,
) -> Result<Decoded, DnsError> {
    let length = packet.len();
    if !(HEADER_LENGTH..=MAX_PACKET_LENGTH).contains(&length) {
        return Err(DnsError::Unverified);
    }
    let header_id = read_u16(packet, 0)?;
    let flags = read_u16(packet, 2)?;
    let questions = read_u16(packet, 4)?;
    let answers = read_u16(packet, 6)?;
    let authorities = read_u16(packet, 8)?;
    let additionals = read_u16(packet, 10)?;
    if i64::from(header_id) != id
        || flags & 0x8000 == 0
        || flags & 0x7800 != 0
        || flags & 0x000F != 0
        || questions != 1
    {
        return Err(DnsError::Unverified);
    }
    let mut offset = HEADER_LENGTH;
    let question = read_name(packet, &mut offset)?;
    let question_type = read_u16(packet, offset)?;
    let question_class = read_u16(packet, offset + 2)?;
    offset += 4;
    let expected: Vec<u8> = match absolute_fqdn.split_last() {
        Some((_, host)) => host.to_ascii_lowercase(),
        None => Vec::new(),
    };
    if question != expected || i64::from(question_type) != qtype || question_class != CLASS_IN {
        return Err(DnsError::Unverified);
    }
    if flags & 0x0200 != 0 {
        return Ok(Decoded::Truncated);
    }
    if u32::from(answers) + u32::from(authorities) + u32::from(additionals) > MAX_RECORDS {
        return Err(DnsError::Limit);
    }
    let mut records: Vec<u8> = vec![0, 0];
    let mut count: u16 = 0;
    for (section_is_answer, section_count) in
        [(true, answers), (false, authorities), (false, additionals)]
    {
        for _ in 0..section_count {
            let owner = read_name(packet, &mut offset)?;
            let record_type = read_u16(packet, offset)?;
            let record_class = read_u16(packet, offset + 2)?;
            let ttl = read_u32(packet, offset + 4)?;
            let data_length = usize::from(read_u16(packet, offset + 8)?);
            offset += 10;
            let end = offset + data_length;
            let data = packet.get(offset..end).ok_or(DnsError::Unverified)?;
            if matches!(record_type, TYPE_A | TYPE_AAAA | TYPE_CNAME) {
                if record_class != CLASS_IN {
                    return Err(DnsError::Unverified);
                }
                let mut record: Vec<u8> = Vec::with_capacity(8 + owner.len() + data.len());
                record.push(u8::try_from(record_type).map_err(|_| DnsError::Unverified)?);
                record.extend_from_slice(&ttl.to_be_bytes());
                push_text(&mut record, &owner)?;
                if record_type == TYPE_CNAME {
                    let mut cursor = offset;
                    let target = read_name(packet, &mut cursor)?;
                    if cursor != end {
                        return Err(DnsError::Unverified);
                    }
                    push_text(&mut record, &target)?;
                } else {
                    let expected_length = if record_type == TYPE_A { 4 } else { 16 };
                    if data_length != expected_length {
                        return Err(DnsError::Unverified);
                    }
                    record.extend_from_slice(data);
                }
                if section_is_answer {
                    records.extend_from_slice(&record);
                    count += 1;
                }
            }
            if section_is_answer && record_type == TYPE_DNAME {
                return Err(DnsError::Unverified);
            }
            offset = end;
        }
    }
    if offset != length {
        return Err(DnsError::Unverified);
    }
    for (slot, byte) in records.iter_mut().zip(count.to_be_bytes()) {
        *slot = byte;
    }
    Ok(Decoded::Records(records))
}

fn push_text(record: &mut Vec<u8>, text: &[u8]) -> Result<(), DnsError> {
    record.push(u8::try_from(text.len()).map_err(|_| DnsError::Unverified)?);
    record.extend_from_slice(text);
    Ok(())
}

fn read_u16(packet: &[u8], offset: usize) -> Result<u16, DnsError> {
    packet
        .get(offset..)
        .and_then(|rest| rest.first_chunk::<2>())
        .map(|bytes| u16::from_be_bytes(*bytes))
        .ok_or(DnsError::Unverified)
}

fn read_u32(packet: &[u8], offset: usize) -> Result<u32, DnsError> {
    packet
        .get(offset..)
        .and_then(|rest| rest.first_chunk::<4>())
        .map(|bytes| u32::from_be_bytes(*bytes))
        .ok_or(DnsError::Unverified)
}

/// Reads a possibly compressed name and returns it lower-cased with dots.
///
/// Compression pointers must point backwards and behind the header; no
/// position is visited twice and at most 129 positions are visited.
fn read_name(packet: &[u8], offset: &mut usize) -> Result<Vec<u8>, DnsError> {
    let mut position = *offset;
    let mut consumed: Option<usize> = None;
    let mut name: Vec<u8> = Vec::new();
    let mut visited: Vec<usize> = Vec::new();
    let mut expanded: usize = 1;
    loop {
        if visited.contains(&position) || visited.len() > MAX_NAME_STEPS {
            return Err(DnsError::Unverified);
        }
        visited.push(position);
        let byte = *packet.get(position).ok_or(DnsError::Unverified)?;
        if byte & 0xC0 == 0xC0 {
            let low = *packet.get(position + 1).ok_or(DnsError::Unverified)?;
            let pointer = (usize::from(byte & 0x3F) << 8) | usize::from(low);
            if pointer < HEADER_LENGTH || pointer >= position {
                return Err(DnsError::Unverified);
            }
            if consumed.is_none() {
                consumed = Some(position + 2);
            }
            position = pointer;
            continue;
        }
        if byte & 0xC0 != 0 {
            return Err(DnsError::Unverified);
        }
        position += 1;
        if byte == 0 {
            *offset = consumed.unwrap_or(position);
            return Ok(name);
        }
        let label_length = usize::from(byte);
        let label = packet
            .get(position..position + label_length)
            .ok_or(DnsError::Unverified)?;
        if !label.iter().all(|character| {
            character.is_ascii_alphanumeric() || *character == b'_' || *character == b'-'
        }) {
            return Err(DnsError::Unverified);
        }
        expanded += label_length + 1;
        if expanded > MAX_EXPANDED_NAME {
            return Err(DnsError::Unverified);
        }
        if !name.is_empty() {
            name.push(b'.');
        }
        name.extend(label.iter().map(u8::to_ascii_lowercase));
        position += label_length;
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn response(flags: u16, answers: &[&[u8]]) -> Vec<u8> {
        response_for(TYPE_A, flags, answers)
    }

    fn response_for(query_type: u16, flags: u16, answers: &[&[u8]]) -> Vec<u8> {
        let mut packet = Vec::new();
        packet.extend_from_slice(&0x1234u16.to_be_bytes());
        packet.extend_from_slice(&flags.to_be_bytes());
        packet.extend_from_slice(&1u16.to_be_bytes());
        packet.extend_from_slice(&u16::try_from(answers.len()).unwrap().to_be_bytes());
        packet.extend_from_slice(&[0, 0, 0, 0]);
        packet.extend_from_slice(b"\x07example\x04test\x00");
        packet.extend_from_slice(&query_type.to_be_bytes());
        packet.extend_from_slice(&CLASS_IN.to_be_bytes());
        for answer in answers {
            packet.extend_from_slice(answer);
        }
        packet
    }

    #[test]
    fn decodes_compressed_answers() {
        let address = b"\xC0\x0C\x00\x01\x00\x01\x00\x00\x00\x3C\x00\x04\xC0\x00\x02\x01";
        let packet = response(0x8180, &[address]);
        let Decoded::Records(records) = decode(&packet, 0x1234, b"Example.TEST.", 1).unwrap()
        else {
            panic!("records expected");
        };
        assert_eq!(
            records,
            b"\x00\x01\x01\x00\x00\x00\x3C\x0Cexample.test\xC0\x00\x02\x01"
        );
    }

    #[test]
    fn writes_the_record_type_of_an_aaaa_answer() {
        // The PHP adapter reads the type byte: 1 is A, 5 CNAME, 28 AAAA.
        let address = b"\xC0\x0C\x00\x1C\x00\x01\x00\x00\x00\x3C\x00\x10\x20\x01\x0D\xB8\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x01";
        let packet = response_for(TYPE_AAAA, 0x8180, &[address]);
        let Decoded::Records(records) = decode(&packet, 0x1234, b"example.test.", 28).unwrap()
        else {
            panic!("records expected");
        };
        assert_eq!(
            records,
            b"\x00\x01\x1C\x00\x00\x00\x3C\x0Cexample.test\x20\x01\x0D\xB8\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x01"
        );
    }

    #[test]
    fn rejects_mismatches_and_malformed_input() {
        let address = b"\xC0\x0C\x00\x01\x00\x01\x00\x00\x00\x3C\x00\x04\xC0\x00\x02\x01";
        let packet = response(0x8180, &[address]);
        assert_eq!(
            decode(&packet, 0x1235, b"example.test.", 1),
            Err(DnsError::Unverified)
        );
        assert_eq!(
            decode(&packet, 0x1234, b"other.test.", 1),
            Err(DnsError::Unverified)
        );
        assert_eq!(
            decode(&packet, 0x1234, b"example.test.", 28),
            Err(DnsError::Unverified)
        );
        assert_eq!(
            decode(&packet[..packet.len() - 1], 0x1234, b"example.test.", 1),
            Err(DnsError::Unverified)
        );
        let forward = b"\xC0\x40\x00\x01\x00\x01\x00\x00\x00\x3C\x00\x04\xC0\x00\x02\x01";
        assert_eq!(
            decode(&response(0x8180, &[forward]), 0x1234, b"example.test.", 1),
            Err(DnsError::Unverified)
        );
        assert_eq!(
            decode(&response(0x8380, &[]), 0x1234, b"example.test.", 1),
            Ok(Decoded::Truncated)
        );
        assert_eq!(
            decode(&response(0x8183, &[]), 0x1234, b"example.test.", 1),
            Err(DnsError::Unverified)
        );
    }
}
