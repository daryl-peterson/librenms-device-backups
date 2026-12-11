#!/usr/bin/env python3
"""Write a readable configuration snapshot of one Sensaphone WEB600.

Uses only Modbus TCP read requests. Source for register addresses:
https://sensaphone.com/content/Products/WEB600/LIT-0148_v2.4_WEB.pdf#page=38
"""

import argparse
import ipaddress
import json
import math
import os
import socket
import struct
import sys
from datetime import datetime, timezone


class RegisterUnavailable(Exception):
    pass


class Web600:
    def __init__(self, connection, unit, order):
        self.connection = connection
        self.unit = unit
        self.order = order
        self.transaction = 0

    def receive(self, size):
        data = bytearray()
        while len(data) < size:
            chunk = self.connection.recv(size - len(data))
            if not chunk:
                raise ConnectionError("The device closed the Modbus connection.")
            data.extend(chunk)
        return bytes(data)

    def read(self, function, address, count):
        if function not in (1, 2, 3, 4):
            raise ValueError("Only Modbus read functions are supported.")
        self.transaction = (self.transaction + 1) % 65536
        self.connection.sendall(struct.pack(">HHHBBHH", self.transaction, 0, 6,
                                            self.unit, function, address, count))
        try:
            header = self.receive(7)
        except TimeoutError as error:
            raise TimeoutError(f"No Modbus reply for unit {self.unit}, function {function}, address {address}.") from error
        transaction, protocol, length, unit = struct.unpack(">HHHB", header)
        if (transaction, protocol, unit) != (self.transaction, 0, self.unit) or not 3 <= length <= 254:
            raise ConnectionError("Unexpected Modbus response header.")
        response = self.receive(length - 1)
        if len(response) == 2 and response[0] == (function | 0x80):
            if response[1] in (1, 2, 3):
                raise RegisterUnavailable(f"Modbus exception {response[1]} at register {address}")
            raise ConnectionError(f"The device replied with Modbus exception {response[1]}.")
        size = (count + 7) // 8 if function in (1, 2) else count * 2
        if response[:2] != bytes([function, size]) or len(response) != size + 2:
            raise ConnectionError("Unexpected Modbus response data.")
        return response[2:]

    def value(self, function, address, encoding, count):
        raw = self.read(function, address, count)
        if encoding == "bit":
            return "yes" if raw[0] & 1 else "no"
        if encoding == "text":
            return json.dumps(raw.split(b"\0", 1)[0].decode("utf-8", errors="replace"), ensure_ascii=False)
        if encoding == "bitmap":
            return raw.hex(" ")
        words = [raw[i:i + 2] for i in range(0, len(raw), 2)]
        if self.order == "little":
            words = [word[::-1] for word in words]
        if self.order != "network":
            words.reverse()
        ordered = b"".join(words)
        if encoding == "ipv4":
            return str(ipaddress.IPv4Address(ordered))
        if encoding == "float":
            number = struct.unpack(">f", ordered)[0]
            return f"{number:.7g}" if math.isfinite(number) else "unavailable (non-finite value)"
        if encoding == "calibration":
            return f"{int.from_bytes(ordered, 'big', signed=True) / 100:.2f}"
        return str(int.from_bytes(ordered, "big"))


# Function code, address, representation, read count, and label.
SYSTEM = (
    (3, 512, "text", 16, "Device name"),
    (3, 552, "text", 16, "Description"),
    (3, 592, "text", 16, "Location"),
    (3, 637, "number", 1, "Escalation delay (minutes)"),
    (1, 256, "bit", 1, "Automatic daylight saving"),
    (3, 640, "number", 1, "Modbus mode code"),
    (3, 641, "number", 1, "Modbus byte-order code"),
    (3, 642, "number", 1, "Modbus TCP port"),
)
NETWORK = (
    (4, 0, "ipv4", 2, "DNS server"),
    (4, 2, "ipv4", 2, "Gateway"),
    (4, 4, "ipv4", 2, "IP address"),
    (4, 6, "ipv4", 2, "Subnet mask"),
    (4, 8, "number", 1, "Web port"),
    (2, 0, "bit", 1, "DHCP"),
    (3, 0, "number", 1, "SMTP port"),
    (3, 1, "text", 16, "SMTP server"),
    (3, 37, "text", 16, "Sender address"),
    (2, 1, "bit", 1, "SMTP authentication enabled"),
    (2, 3, "bit", 1, "SNMP enabled"),
    (3, 288, "text", 16, "SNMP manager"),
    (3, 324, "text", 16, "Time server"),
)
INPUT = (
    (1, 1536, "bit", 1, "Input enabled"),
    (1, 1537, "bit", 1, "Alarm enabled"),
    (1, 1540, "bit", 1, "Return-to-normal alarm"),
    (3, 10595, "text", 16, "Name"),
    (3, 10631, "number", 1, "Input type code"),
    (3, 10496, "calibration", 1, "Calibration"),
    (3, 10583, "float", 2, "Low alarm limit"),
    (3, 10585, "float", 2, "High alarm limit"),
    (3, 10587, "float", 2, "4–20 mA low range"),
    (3, 10589, "float", 2, "4–20 mA high range"),
    (3, 10591, "float", 2, "Gauge low limit"),
    (3, 10593, "float", 2, "Gauge high limit"),
    (3, 10632, "text", 8, "Custom units"),
    (3, 10627, "number", 1, "Alarm recognition time (seconds)"),
    (3, 10629, "number", 1, "Alarm reset time (seconds)"),
    (3, 10500, "number", 2, "Normal logging interval (seconds)"),
    (3, 10502, "number", 2, "Alarm logging interval (seconds)"),
)
PROFILE = (
    (1, 512, "bit", 1, "Profile enabled"),
    (3, 768, "number", 1, "Access level code"),
    (3, 769, "number", 1, "Escalation priority"),
    (3, 772, "text", 16, "Full name"),
    (3, 796, "text", 8, "Login name"),
    (3, 828, "bitmap", 21, "Weekly schedule bitmap (hex)"),
)
CONTACT = (
    (1, 768, "bit", 1, "Contact enabled"),
    (3, 2144, "text", 32, "Destination"),
    (3, 2180, "number", 1, "Delivery method code"),
    (3, 2206, "bitmap", 21, "Weekly schedule bitmap (hex)"),
)
INPUT_TYPES = {0: "Normally open", 1: "Normally closed", 2: "2.8k thermistor °F",
               3: "2.8k thermistor °C", 4: "10k thermistor °F", 5: "10k thermistor °C",
               6: "4–20 mA", 12: "Internal battery", 13: "Input power"}
CODE_LABELS = {
    "Input type code": INPUT_TYPES,
    "Access level code": {0: "Disabled", 1: "Read-only", 2: "Read/write"},
    "Delivery method code": {3: "Email/SMS", 9: "SNMP trap"},
    "Modbus mode code": {0: "Disabled", 1: "Read-only", 2: "Read/write"},
    "Modbus byte-order code": {0: "Modbus default", 1: "Network byte order", 2: "Little-endian"},
}


def report(client, host, port, stable=False):
    client.read(3, 512, 16)  # Require a working configuration read before producing a report.
    lines = [
        "Sensaphone WEB600 configuration snapshot",
        f"Source: {host}:{port} (Modbus unit {client.unit})",
        f"Numeric byte order used: {client.order}",
        "Keep programming.bin for native restoration. Record firmware and relay rules in the web UI.",
        "Passwords and SNMP community strings are omitted. Retrieve them from your credential store.",
    ]
    if not stable:
        lines.insert(2, f"Captured: {datetime.now(timezone.utc).isoformat(timespec='seconds')}")
    else:
        lines.append("Display gauge bounds are omitted because they can change with live readings.")
    unavailable = 0

    def section(title, fields, index=0, word_stride=0, bit_stride=0):
        nonlocal unavailable
        lines.extend(("", f"[{title}]"))
        for function, base, encoding, count, name in fields:
            address = base + index * (bit_stride if function in (1, 2) else word_stride)
            try:
                value = client.value(function, address, encoding, count)
                if name in CODE_LABELS and (description := CODE_LABELS[name].get(int(value))):
                    value = f"{description} ({value})"
            except RegisterUnavailable as error:
                value = f"unavailable ({error})"
                unavailable += 1
            lines.append(f"{name}: {value}")

    section("System", SYSTEM)
    section("Network and notifications", NETWORK)
    inputs = tuple(field for field in INPUT if not stable or field[1] not in (10591, 10593))
    for index, name in enumerate(("Power", "Battery", *(f"Zone {n}" for n in range(1, 7)))):
        section(name, inputs, index, word_stride=169, bit_stride=32)
    for index in range(8):
        section(f"User profile {index + 1}", PROFILE, index, word_stride=8639, bit_stride=10)
        for contact in range(4):
            section(f"Profile {index + 1}, contact {contact + 1}", CONTACT,
                    index * 6 + contact, word_stride=87, bit_stride=8)
    lines.extend(("", f"Unavailable fields: {unavailable}.",
                  "Schedules use the manufacturer's 42-byte weekly bitmap. Check the web UI for displayed times."))
    return "\n".join(lines) + "\n", unavailable


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("host", help="Hostname or IP of the WEB600 with Modbus TCP enabled")
    parser.add_argument("--port", type=int, default=502, metavar="PORT")
    parser.add_argument("--unit", type=int, default=1, metavar="ID")
    parser.add_argument("--byte-order", choices=("modbus", "network", "little"), default="modbus",
                        help="Match Setup → Modbus → Bit Representation (default: modbus)")
    action = parser.add_mutually_exclusive_group(required=True)
    action.add_argument("--output", metavar="FILE", help="New text file to write, with owner-only permissions")
    action.add_argument("--probe", action="store_true", help="Test a single configuration read")
    parser.add_argument("--stable", action="store_true", help="Omit the capture timestamp for change detection")
    args = parser.parse_args()
    if not 1 <= args.port <= 65535 or not 0 <= args.unit <= 255:
        parser.error("port must be 1–65535 and unit must be 0–255")
    try:
        with socket.create_connection((args.host, args.port), timeout=5) as connection:
            client = Web600(connection, args.unit, args.byte_order)
            if args.probe:
                client.read(3, 512, 16)
                return
            text, unavailable = report(client, args.host, args.port, args.stable)
        descriptor = os.open(args.output, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(descriptor, "w", encoding="utf-8") as output:
            output.write(text)
    except (OSError, RegisterUnavailable) as error:
        parser.exit(1, f"WEB600 dump failed: {error}\n")
    print(f"Wrote {args.output}. {unavailable} fields unavailable.")


if __name__ == "__main__":
    main()
