// The panel client of the Go nodes in service, as they run it.
module xboard.test/v2bx-client

go 1.27.3

require github.com/InazumaV/V2bX v0.0.0-00010101000000-000000000000

require (
	github.com/fsnotify/fsnotify v1.9.0 // indirect
	github.com/go-resty/resty/v2 v2.16.5 // indirect
	github.com/miekg/dns v1.1.73 // indirect
	github.com/sagernet/sing v0.9.6 // indirect
	github.com/sagernet/sing-box v1.14.2 // indirect
	github.com/sirupsen/logrus v1.9.3 // indirect
	github.com/vmihailenco/msgpack/v5 v5.4.1 // indirect
	github.com/vmihailenco/tagparser/v2 v2.0.0 // indirect
	go4.org/netipx v0.0.0-20231129151722-fdeea329fbba // indirect
	golang.org/x/net v0.62.0 // indirect
	golang.org/x/sys v0.49.0 // indirect
)

// The fork the nodes in service are built from.
replace github.com/InazumaV/V2bX => github.com/Shannon-x/V2bX v1.1.202612081109
