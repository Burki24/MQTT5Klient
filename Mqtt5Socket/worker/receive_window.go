package main

import (
	"encoding/binary"
	"io"
	"sync"
)

// Each transport owns a new window. The splitter may keep QoS 2 session state
// across connections independently of the publications seen on this stream.
type receiveWindow struct {
	mu      sync.Mutex
	pending map[uint16]byte
}

func (w *receiveWindow) accept(wire []byte) bool {
	if wire[0]&0xf0 != 0x30 {
		return true
	}
	qos := (wire[0] >> 1) & 3
	if qos != 1 && qos != 2 {
		return true
	}
	offset, end := mqttFrameBounds(wire)
	if end-offset < 4 {
		return true
	}
	body := wire[offset:end]
	identifier := 2 + int(binary.BigEndian.Uint16(body))
	if identifier+2 > len(body) {
		return true
	}
	id := binary.BigEndian.Uint16(body[identifier:])
	if id == 0 {
		return true
	}

	w.mu.Lock()
	defer w.mu.Unlock()
	if _, exists := w.pending[id]; exists {
		return true
	}
	if len(w.pending) == receiveMaximum {
		return false
	}
	if w.pending == nil {
		w.pending = make(map[uint16]byte, receiveMaximum)
	}
	w.pending[id] = qos
	return true
}

func (w *receiveWindow) write(socket io.Writer, wire []byte) bool {
	for len(wire) > 0 {
		offset, end := mqttFrameBounds(wire)
		if end == 0 || !w.writePacket(socket, wire[:end], offset) {
			return false
		}
		wire = wire[end:]
	}
	return true
}

func (w *receiveWindow) writePacket(socket io.Writer, packet []byte, offset int) bool {
	body := packet[offset:]
	var qos byte
	switch packet[0] {
	case 0x40:
		qos = 1
	case 0x70:
		qos = 2
	case 0x50:
		if len(body) > 2 && body[2] >= 0x80 {
			qos = 2
		}
	}
	if qos == 0 || len(body) < 2 {
		return writeComplete(socket, packet)
	}

	// Serialize the small acknowledgement write with the reader's next admission.
	w.mu.Lock()
	defer w.mu.Unlock()
	if !writeComplete(socket, packet) {
		return false
	}
	id := binary.BigEndian.Uint16(body)
	if w.pending[id] == qos {
		delete(w.pending, id)
	}
	return true
}

func mqttFrameBounds(wire []byte) (offset, end int) {
	size := 0
	for index := 1; index < len(wire) && index <= 4; index++ {
		part := wire[index]
		size |= int(part&0x7f) << (7 * (index - 1))
		if part&0x80 == 0 {
			offset = index + 1
			end = offset + size
			if end <= len(wire) {
				return offset, end
			}
			break
		}
	}
	return 0, 0
}

func writeComplete(socket io.Writer, packet []byte) bool {
	written, err := socket.Write(packet)
	return err == nil && written == len(packet)
}
