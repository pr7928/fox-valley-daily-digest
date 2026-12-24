/* Fox Valley Daily Digest — Rail Switch Levels (16 handcrafted, solver-verified) */
(function (root) {
  "use strict";

  var RAIL_SWITCH_LEVELS = [
  {
    "id": 1,
    "tier": "riverfront",
    "tierName": "Riverfront",
    "name": "Batavia Siding",
    "subtitle": "Connect both cars to the depot so Car 1 arrives ahead of Car 2.",
    "hintNote": "Connect Car 1 straight across row 1, then curve Car 2 up into the main line behind it.",
    "rows": 5,
    "cols": 6,
    "budget": 6,
    "depot": {
      "r": 1,
      "c": 5,
      "entryDir": "W"
    },
    "cars": [
      {
        "id": 1,
        "r": 1,
        "c": 0,
        "dir": "E"
      },
      {
        "id": 2,
        "r": 3,
        "c": 0,
        "dir": "E"
      }
    ],
    "obstacles": [
      {
        "r": 0,
        "c": 2,
        "kind": "pines"
      },
      {
        "r": 0,
        "c": 3,
        "kind": "pines"
      },
      {
        "r": 4,
        "c": 4,
        "kind": "pond"
      },
      {
        "r": 2,
        "c": 1,
        "kind": "boulder"
      }
    ],
    "fixedTracks": [
      {
        "r": 1,
        "c": 3,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 1,
        "c": 4,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      }
    ],
    "solution": {
      "tracks": [
        {
          "r": 1,
          "c": 1,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 1,
          "c": 2,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 1,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 2,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 3,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        },
        {
          "r": 2,
          "c": 3,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        }
      ],
      "switchStates": {}
    }
  },
  {
    "id": 2,
    "tier": "riverfront",
    "tierName": "Riverfront",
    "name": "Limestone Bend",
    "subtitle": "Route around the quarry boulders so Car 1 clears the merge first.",
    "hintNote": "Run Car 1 along the top straight; curve Car 2 south around the limestone outcrop.",
    "rows": 5,
    "cols": 6,
    "budget": 7,
    "depot": {
      "r": 2,
      "c": 5,
      "entryDir": "W"
    },
    "cars": [
      {
        "id": 1,
        "r": 0,
        "c": 1,
        "dir": "E"
      },
      {
        "id": 2,
        "r": 2,
        "c": 0,
        "dir": "E"
      }
    ],
    "obstacles": [
      {
        "r": 2,
        "c": 2,
        "kind": "boulder"
      },
      {
        "r": 1,
        "c": 1,
        "kind": "pines"
      },
      {
        "r": 4,
        "c": 0,
        "kind": "pond"
      },
      {
        "r": 0,
        "c": 5,
        "kind": "pines"
      }
    ],
    "fixedTracks": [
      {
        "r": 2,
        "c": 4,
        "type": "switch",
        "stem": "E",
        "branchA": "N",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 1,
        "c": 4,
        "type": "track",
        "conns": [
          "N",
          "S"
        ]
      },
      {
        "r": 0,
        "c": 4,
        "type": "track",
        "conns": [
          "W",
          "S"
        ]
      }
    ],
    "solution": {
      "tracks": [
        {
          "r": 0,
          "c": 2,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 0,
          "c": 3,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 2,
          "c": 1,
          "type": "track",
          "conns": [
            "W",
            "S"
          ]
        },
        {
          "r": 3,
          "c": 1,
          "type": "track",
          "conns": [
            "N",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 2,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 3,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        }
      ],
      "switchStates": {}
    }
  },
  {
    "id": 3,
    "tier": "riverfront",
    "tierName": "Riverfront",
    "name": "Geneva Curve",
    "subtitle": "Car 2 starts closer to the depot. Give it a longer scenic detour so Car 1 wins the race.",
    "hintNote": "Send Car 2 south around the pine grove before curving back north to the merge.",
    "rows": 5,
    "cols": 6,
    "budget": 9,
    "depot": {
      "r": 1,
      "c": 5,
      "entryDir": "W"
    },
    "cars": [
      {
        "id": 1,
        "r": 1,
        "c": 0,
        "dir": "E"
      },
      {
        "id": 2,
        "r": 2,
        "c": 2,
        "dir": "S"
      }
    ],
    "obstacles": [
      {
        "r": 0,
        "c": 0,
        "kind": "pines"
      },
      {
        "r": 3,
        "c": 3,
        "kind": "pines"
      },
      {
        "r": 0,
        "c": 4,
        "kind": "boulder"
      },
      {
        "r": 4,
        "c": 0,
        "kind": "pond"
      }
    ],
    "fixedTracks": [
      {
        "r": 1,
        "c": 4,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      }
    ],
    "solution": {
      "tracks": [
        {
          "r": 1,
          "c": 1,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 1,
          "c": 2,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 1,
          "c": 3,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 2,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        },
        {
          "r": 4,
          "c": 2,
          "type": "track",
          "conns": [
            "N",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 3,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        },
        {
          "r": 3,
          "c": 4,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        },
        {
          "r": 2,
          "c": 4,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        }
      ],
      "switchStates": {}
    }
  },
  {
    "id": 4,
    "tier": "riverfront",
    "tierName": "Riverfront",
    "name": "Riverfront Crossing",
    "subtitle": "Both lines share a diamond crossing. Stagger their paths so they cross on different beats.",
    "hintNote": "Car 1 passes straight east through the crossing at beat 3; Car 2 passes south through it one beat later.",
    "rows": 5,
    "cols": 7,
    "budget": 9,
    "depot": {
      "r": 2,
      "c": 6,
      "entryDir": "W"
    },
    "cars": [
      {
        "id": 1,
        "r": 2,
        "c": 0,
        "dir": "E"
      },
      {
        "id": 2,
        "r": 0,
        "c": 1,
        "dir": "E"
      }
    ],
    "obstacles": [
      {
        "r": 1,
        "c": 1,
        "kind": "boulder"
      },
      {
        "r": 3,
        "c": 1,
        "kind": "pond"
      },
      {
        "r": 0,
        "c": 5,
        "kind": "pines"
      },
      {
        "r": 4,
        "c": 6,
        "kind": "pines"
      }
    ],
    "fixedTracks": [
      {
        "r": 2,
        "c": 3,
        "type": "cross"
      },
      {
        "r": 2,
        "c": 5,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      }
    ],
    "solution": {
      "tracks": [
        {
          "r": 2,
          "c": 1,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 2,
          "c": 2,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 2,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 0,
          "c": 2,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 0,
          "c": 3,
          "type": "track",
          "conns": [
            "W",
            "S"
          ]
        },
        {
          "r": 1,
          "c": 3,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        },
        {
          "r": 3,
          "c": 3,
          "type": "track",
          "conns": [
            "N",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 5,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        }
      ],
      "switchStates": {}
    }
  },
  {
    "id": 5,
    "tier": "riverfront",
    "tierName": "Riverfront",
    "name": "Mill Creek Loop",
    "subtitle": "Both cars begin near the western woods. Sweep Car 2 along the creek bank so Car 1 couples first.",
    "hintNote": "Run Car 1 cleanly along the northern bank and bend Car 2 south around the creek pond.",
    "rows": 5,
    "cols": 7,
    "budget": 8,
    "depot": {
      "r": 2,
      "c": 6,
      "entryDir": "W"
    },
    "cars": [
      {
        "id": 1,
        "r": 0,
        "c": 2,
        "dir": "E"
      },
      {
        "id": 2,
        "r": 3,
        "c": 1,
        "dir": "S"
      }
    ],
    "obstacles": [
      {
        "r": 2,
        "c": 1,
        "kind": "pond"
      },
      {
        "r": 2,
        "c": 2,
        "kind": "pond"
      },
      {
        "r": 1,
        "c": 4,
        "kind": "boulder"
      },
      {
        "r": 3,
        "c": 4,
        "kind": "pines"
      }
    ],
    "fixedTracks": [
      {
        "r": 2,
        "c": 5,
        "type": "switch",
        "stem": "E",
        "branchA": "N",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 0,
        "c": 5,
        "type": "track",
        "conns": [
          "W",
          "S"
        ]
      },
      {
        "r": 1,
        "c": 5,
        "type": "track",
        "conns": [
          "N",
          "S"
        ]
      }
    ],
    "solution": {
      "tracks": [
        {
          "r": 0,
          "c": 3,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 0,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 1,
          "type": "track",
          "conns": [
            "N",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 2,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 3,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 5,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        },
        {
          "r": 3,
          "c": 5,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        }
      ],
      "switchStates": {}
    }
  },
  {
    "id": 6,
    "tier": "switchyard",
    "tierName": "Switchyard",
    "name": "First Switch",
    "subtitle": "Click a Brass Switch to toggle its lit branch before running the train.",
    "hintNote": "Toggle the brass switch at row 2 east so Car 1 takes the straight line into the depot.",
    "rows": 5,
    "cols": 7,
    "budget": 6,
    "depot": {
      "r": 2,
      "c": 6,
      "entryDir": "W"
    },
    "cars": [
      {
        "id": 1,
        "r": 2,
        "c": 0,
        "dir": "E"
      },
      {
        "id": 2,
        "r": 4,
        "c": 1,
        "dir": "E"
      }
    ],
    "obstacles": [
      {
        "r": 0,
        "c": 2,
        "kind": "boulder"
      },
      {
        "r": 0,
        "c": 3,
        "kind": "pines"
      },
      {
        "r": 1,
        "c": 4,
        "kind": "pines"
      },
      {
        "r": 3,
        "c": 0,
        "kind": "pond"
      }
    ],
    "fixedTracks": [
      {
        "r": 2,
        "c": 2,
        "type": "switch",
        "stem": "W",
        "branchA": "N",
        "branchB": "E",
        "active": 0,
        "autoFlip": false,
        "toggleable": true
      },
      {
        "r": 1,
        "c": 2,
        "type": "track",
        "conns": [
          "S",
          "E"
        ]
      },
      {
        "r": 1,
        "c": 3,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 2,
        "c": 5,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 4,
        "c": 2,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 4,
        "c": 3,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      }
    ],
    "solution": {
      "tracks": [
        {
          "r": 2,
          "c": 1,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 2,
          "c": 3,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 2,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 5,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        },
        {
          "r": 3,
          "c": 5,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        }
      ],
      "switchStates": {
        "2,2": 1
      }
    }
  },
  {
    "id": 7,
    "tier": "switchyard",
    "tierName": "Switchyard",
    "name": "Auto-Flip Siding",
    "subtitle": "Auto-Flip switches alternate branches after each car passes. Send Car 2 onto the delay loop first.",
    "hintNote": "Toggle the Auto-Flip switch south so Car 2 takes the lower loop first; it flips east for Car 1.",
    "rows": 5,
    "cols": 7,
    "budget": 7,
    "depot": {
      "r": 2,
      "c": 6,
      "entryDir": "W"
    },
    "cars": [
      {
        "id": 2,
        "r": 2,
        "c": 1,
        "dir": "E"
      },
      {
        "id": 1,
        "r": 0,
        "c": 0,
        "dir": "E"
      }
    ],
    "obstacles": [
      {
        "r": 1,
        "c": 3,
        "kind": "boulder"
      },
      {
        "r": 3,
        "c": 4,
        "kind": "pines"
      },
      {
        "r": 4,
        "c": 0,
        "kind": "pond"
      },
      {
        "r": 0,
        "c": 5,
        "kind": "pines"
      }
    ],
    "fixedTracks": [
      {
        "r": 2,
        "c": 2,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "N",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 2,
        "c": 3,
        "type": "switch",
        "stem": "W",
        "branchA": "E",
        "branchB": "S",
        "active": 0,
        "autoFlip": true,
        "toggleable": true
      },
      {
        "r": 2,
        "c": 5,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 0,
        "c": 1,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 0,
        "c": 2,
        "type": "track",
        "conns": [
          "W",
          "S"
        ]
      }
    ],
    "solution": {
      "tracks": [
        {
          "r": 1,
          "c": 2,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        },
        {
          "r": 2,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 3,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        },
        {
          "r": 4,
          "c": 3,
          "type": "track",
          "conns": [
            "N",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 5,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        },
        {
          "r": 3,
          "c": 5,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        }
      ],
      "switchStates": {
        "2,3": 1
      }
    }
  },
  {
    "id": 8,
    "tier": "switchyard",
    "tierName": "Switchyard",
    "name": "Fox River Merge",
    "subtitle": "Flip the western switch north for Car 1 and route Car 2 around the limestone boulders.",
    "hintNote": "Toggle the switch at row 2 north for Car 1; curve Car 2 south along row 4 to join behind it.",
    "rows": 5,
    "cols": 7,
    "budget": 9,
    "depot": {
      "r": 1,
      "c": 6,
      "entryDir": "W"
    },
    "cars": [
      {
        "id": 1,
        "r": 2,
        "c": 0,
        "dir": "E"
      },
      {
        "id": 2,
        "r": 3,
        "c": 0,
        "dir": "E"
      }
    ],
    "obstacles": [
      {
        "r": 2,
        "c": 3,
        "kind": "boulder"
      },
      {
        "r": 0,
        "c": 5,
        "kind": "pines"
      },
      {
        "r": 4,
        "c": 2,
        "kind": "pond"
      },
      {
        "r": 3,
        "c": 4,
        "kind": "boulder"
      }
    ],
    "fixedTracks": [
      {
        "r": 2,
        "c": 1,
        "type": "switch",
        "stem": "W",
        "branchA": "S",
        "branchB": "N",
        "active": 0,
        "autoFlip": false,
        "toggleable": true
      },
      {
        "r": 1,
        "c": 5,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 1,
        "c": 3,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 3,
        "c": 2,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 3,
        "c": 3,
        "type": "track",
        "conns": [
          "W",
          "S"
        ]
      }
    ],
    "solution": {
      "tracks": [
        {
          "r": 1,
          "c": 1,
          "type": "track",
          "conns": [
            "S",
            "E"
          ]
        },
        {
          "r": 1,
          "c": 2,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 1,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 1,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 3,
          "type": "track",
          "conns": [
            "N",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 5,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        },
        {
          "r": 3,
          "c": 5,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        },
        {
          "r": 2,
          "c": 5,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        }
      ],
      "switchStates": {
        "2,1": 1
      }
    }
  },
  {
    "id": 9,
    "tier": "switchyard",
    "tierName": "Switchyard",
    "name": "St. Charles Wye",
    "subtitle": "Feed both cars into the central Auto-Flip Wye so Car 2 loops north while Car 1 sprints straight.",
    "hintNote": "Point the Auto-Flip switch north so Car 2 takes the longer upper loop first.",
    "rows": 6,
    "cols": 7,
    "budget": 8,
    "depot": {
      "r": 3,
      "c": 6,
      "entryDir": "W"
    },
    "cars": [
      {
        "id": 2,
        "r": 3,
        "c": 1,
        "dir": "E"
      },
      {
        "id": 1,
        "r": 5,
        "c": 0,
        "dir": "E"
      }
    ],
    "obstacles": [
      {
        "r": 1,
        "c": 4,
        "kind": "boulder"
      },
      {
        "r": 2,
        "c": 4,
        "kind": "pines"
      },
      {
        "r": 5,
        "c": 5,
        "kind": "pond"
      },
      {
        "r": 0,
        "c": 0,
        "kind": "pines"
      }
    ],
    "fixedTracks": [
      {
        "r": 3,
        "c": 2,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 3,
        "c": 3,
        "type": "switch",
        "stem": "W",
        "branchA": "E",
        "branchB": "N",
        "active": 0,
        "autoFlip": true,
        "toggleable": true
      },
      {
        "r": 3,
        "c": 5,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "N",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 0,
        "c": 3,
        "type": "track",
        "conns": [
          "S",
          "E"
        ]
      },
      {
        "r": 0,
        "c": 4,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 0,
        "c": 5,
        "type": "track",
        "conns": [
          "W",
          "S"
        ]
      }
    ],
    "solution": {
      "tracks": [
        {
          "r": 5,
          "c": 1,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 5,
          "c": 2,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        },
        {
          "r": 4,
          "c": 2,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        },
        {
          "r": 3,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 2,
          "c": 3,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        },
        {
          "r": 1,
          "c": 3,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        },
        {
          "r": 1,
          "c": 5,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        },
        {
          "r": 2,
          "c": 5,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        }
      ],
      "switchStates": {
        "3,3": 1
      }
    }
  },
  {
    "id": 10,
    "tier": "switchyard",
    "tierName": "Switchyard",
    "name": "Double Sidings",
    "subtitle": "Car 2 starts with a direct shot to the depot. Divert it into a southern loop so Car 1 crosses first.",
    "hintNote": "Toggle the western switch south to detour Car 2 around the siding before it hits the crossing.",
    "rows": 6,
    "cols": 7,
    "budget": 7,
    "depot": {
      "r": 2,
      "c": 6,
      "entryDir": "W"
    },
    "cars": [
      {
        "id": 1,
        "r": 0,
        "c": 3,
        "dir": "S"
      },
      {
        "id": 2,
        "r": 2,
        "c": 0,
        "dir": "E"
      }
    ],
    "obstacles": [
      {
        "r": 1,
        "c": 1,
        "kind": "pines"
      },
      {
        "r": 4,
        "c": 4,
        "kind": "boulder"
      },
      {
        "r": 0,
        "c": 5,
        "kind": "boulder"
      },
      {
        "r": 5,
        "c": 6,
        "kind": "pond"
      }
    ],
    "fixedTracks": [
      {
        "r": 2,
        "c": 3,
        "type": "cross"
      },
      {
        "r": 2,
        "c": 1,
        "type": "switch",
        "stem": "W",
        "branchA": "E",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": true
      },
      {
        "r": 2,
        "c": 2,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 2,
        "c": 5,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 3,
        "c": 3,
        "type": "track",
        "conns": [
          "N",
          "E"
        ]
      },
      {
        "r": 3,
        "c": 5,
        "type": "track",
        "conns": [
          "W",
          "N"
        ]
      }
    ],
    "solution": {
      "tracks": [
        {
          "r": 1,
          "c": 3,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        },
        {
          "r": 2,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 1,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        },
        {
          "r": 4,
          "c": 1,
          "type": "track",
          "conns": [
            "N",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 2,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        },
        {
          "r": 3,
          "c": 2,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        },
        {
          "r": 3,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        }
      ],
      "switchStates": {
        "2,1": 1
      }
    }
  },
  {
    "id": 11,
    "tier": "switchyard",
    "tierName": "Switchyard",
    "name": "Quarry Bypass",
    "subtitle": "Use an Auto-Flip switch to split two cars sharing the quarry approach onto short and long bypasses.",
    "hintNote": "Let Car 2 hit the Auto-Flip switch first and swing south around the quarry; Car 1 then takes the straight road.",
    "rows": 6,
    "cols": 8,
    "budget": 7,
    "depot": {
      "r": 2,
      "c": 7,
      "entryDir": "W"
    },
    "cars": [
      {
        "id": 2,
        "r": 2,
        "c": 1,
        "dir": "E"
      },
      {
        "id": 1,
        "r": 0,
        "c": 0,
        "dir": "E"
      }
    ],
    "obstacles": [
      {
        "r": 1,
        "c": 4,
        "kind": "boulder"
      },
      {
        "r": 3,
        "c": 4,
        "kind": "boulder"
      },
      {
        "r": 3,
        "c": 5,
        "kind": "pond"
      },
      {
        "r": 5,
        "c": 0,
        "kind": "pines"
      },
      {
        "r": 0,
        "c": 7,
        "kind": "pines"
      }
    ],
    "fixedTracks": [
      {
        "r": 2,
        "c": 2,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "N",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 2,
        "c": 3,
        "type": "switch",
        "stem": "W",
        "branchA": "E",
        "branchB": "S",
        "active": 0,
        "autoFlip": true,
        "toggleable": true
      },
      {
        "r": 2,
        "c": 6,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 0,
        "c": 1,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 0,
        "c": 2,
        "type": "track",
        "conns": [
          "W",
          "S"
        ]
      },
      {
        "r": 4,
        "c": 3,
        "type": "track",
        "conns": [
          "N",
          "E"
        ]
      },
      {
        "r": 4,
        "c": 4,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      }
    ],
    "solution": {
      "tracks": [
        {
          "r": 1,
          "c": 2,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        },
        {
          "r": 2,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 2,
          "c": 5,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 3,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        },
        {
          "r": 4,
          "c": 5,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 6,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        },
        {
          "r": 3,
          "c": 6,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        }
      ],
      "switchStates": {
        "2,3": 1
      }
    }
  },
  {
    "id": 12,
    "tier": "express",
    "tierName": "Express",
    "name": "Tri-City Express",
    "subtitle": "Three numbered cars bound for Batavia, Geneva, and St. Charles. Couple them 1, then 2, then 3.",
    "hintNote": "Car 1 takes the straight middle line; Car 2 merges from the north; Car 3 takes the longest southern bend.",
    "rows": 6,
    "cols": 7,
    "budget": 9,
    "depot": {
      "r": 2,
      "c": 6,
      "entryDir": "W"
    },
    "cars": [
      {
        "id": 1,
        "r": 2,
        "c": 1,
        "dir": "E"
      },
      {
        "id": 2,
        "r": 0,
        "c": 1,
        "dir": "E"
      },
      {
        "id": 3,
        "r": 5,
        "c": 0,
        "dir": "E"
      }
    ],
    "obstacles": [
      {
        "r": 1,
        "c": 2,
        "kind": "pines"
      },
      {
        "r": 3,
        "c": 2,
        "kind": "boulder"
      },
      {
        "r": 4,
        "c": 4,
        "kind": "pond"
      },
      {
        "r": 0,
        "c": 6,
        "kind": "pines"
      }
    ],
    "fixedTracks": [
      {
        "r": 2,
        "c": 4,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "N",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 2,
        "c": 5,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 0,
        "c": 2,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 5,
        "c": 1,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 5,
        "c": 2,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 5,
        "c": 3,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      }
    ],
    "solution": {
      "tracks": [
        {
          "r": 2,
          "c": 2,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 2,
          "c": 3,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 0,
          "c": 3,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 0,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "S"
          ]
        },
        {
          "r": 1,
          "c": 4,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        },
        {
          "r": 5,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 5,
          "c": 5,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        },
        {
          "r": 4,
          "c": 5,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        },
        {
          "r": 3,
          "c": 5,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        }
      ],
      "switchStates": {}
    }
  },
  {
    "id": 13,
    "tier": "express",
    "tierName": "Express",
    "name": "Depot Cascade",
    "subtitle": "Car 2 leads Car 1 into the yard while Car 3 trails from the south. Sort all three to arrive back-to-back.",
    "hintNote": "Flip the Auto-Flip switch north so Car 2 loops over the ridge, letting Car 1 pass straight through before Car 3.",
    "rows": 6,
    "cols": 7,
    "budget": 10,
    "depot": {
      "r": 3,
      "c": 6,
      "entryDir": "W"
    },
    "cars": [
      {
        "id": 2,
        "r": 3,
        "c": 1,
        "dir": "E"
      },
      {
        "id": 1,
        "r": 1,
        "c": 0,
        "dir": "E"
      },
      {
        "id": 3,
        "r": 5,
        "c": 0,
        "dir": "E"
      }
    ],
    "obstacles": [
      {
        "r": 0,
        "c": 3,
        "kind": "boulder"
      },
      {
        "r": 2,
        "c": 4,
        "kind": "pines"
      },
      {
        "r": 0,
        "c": 0,
        "kind": "pond"
      },
      {
        "r": 4,
        "c": 2,
        "kind": "boulder"
      }
    ],
    "fixedTracks": [
      {
        "r": 3,
        "c": 2,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "N",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 3,
        "c": 3,
        "type": "switch",
        "stem": "W",
        "branchA": "E",
        "branchB": "N",
        "active": 0,
        "autoFlip": true,
        "toggleable": true
      },
      {
        "r": 3,
        "c": 4,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 3,
        "c": 5,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "N",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 1,
        "c": 3,
        "type": "track",
        "conns": [
          "S",
          "E"
        ]
      },
      {
        "r": 1,
        "c": 4,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 1,
        "c": 5,
        "type": "track",
        "conns": [
          "W",
          "S"
        ]
      },
      {
        "r": 5,
        "c": 1,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 5,
        "c": 2,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      }
    ],
    "solution": {
      "tracks": [
        {
          "r": 1,
          "c": 1,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 1,
          "c": 2,
          "type": "track",
          "conns": [
            "W",
            "S"
          ]
        },
        {
          "r": 2,
          "c": 2,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        },
        {
          "r": 2,
          "c": 3,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        },
        {
          "r": 2,
          "c": 5,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        },
        {
          "r": 5,
          "c": 3,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 5,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 5,
          "c": 5,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        },
        {
          "r": 4,
          "c": 5,
          "type": "track",
          "conns": [
            "S",
            "W"
          ]
        },
        {
          "r": 4,
          "c": 4,
          "type": "track",
          "conns": [
            "E",
            "N"
          ]
        }
      ],
      "switchStates": {
        "3,3": 1
      }
    }
  },
  {
    "id": 14,
    "tier": "express",
    "tierName": "Express",
    "name": "Bridge Overpass",
    "subtitle": "Thread three Express cars through a central diamond crossing without a single collision.",
    "hintNote": "Car 1 sprints straight across row 2; Car 2 crosses north-to-south behind it; Car 3 sweeps around the eastern corner.",
    "rows": 6,
    "cols": 8,
    "budget": 10,
    "depot": {
      "r": 2,
      "c": 7,
      "entryDir": "W"
    },
    "cars": [
      {
        "id": 1,
        "r": 2,
        "c": 0,
        "dir": "E"
      },
      {
        "id": 2,
        "r": 0,
        "c": 1,
        "dir": "E"
      },
      {
        "id": 3,
        "r": 5,
        "c": 0,
        "dir": "E"
      }
    ],
    "obstacles": [
      {
        "r": 1,
        "c": 1,
        "kind": "pines"
      },
      {
        "r": 3,
        "c": 1,
        "kind": "boulder"
      },
      {
        "r": 0,
        "c": 6,
        "kind": "boulder"
      },
      {
        "r": 4,
        "c": 5,
        "kind": "pond"
      }
    ],
    "fixedTracks": [
      {
        "r": 2,
        "c": 3,
        "type": "cross"
      },
      {
        "r": 2,
        "c": 5,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 2,
        "c": 6,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 0,
        "c": 2,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 5,
        "c": 1,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 5,
        "c": 2,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 5,
        "c": 3,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 5,
        "c": 4,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 5,
        "c": 5,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 4,
        "c": 7,
        "type": "track",
        "conns": [
          "S",
          "W"
        ]
      },
      {
        "r": 4,
        "c": 6,
        "type": "track",
        "conns": [
          "E",
          "N"
        ]
      },
      {
        "r": 3,
        "c": 6,
        "type": "track",
        "conns": [
          "S",
          "N"
        ]
      }
    ],
    "solution": {
      "tracks": [
        {
          "r": 2,
          "c": 1,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 2,
          "c": 2,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 2,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 0,
          "c": 3,
          "type": "track",
          "conns": [
            "W",
            "S"
          ]
        },
        {
          "r": 1,
          "c": 3,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        },
        {
          "r": 3,
          "c": 3,
          "type": "track",
          "conns": [
            "N",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 5,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        },
        {
          "r": 5,
          "c": 6,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 5,
          "c": 7,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        }
      ],
      "switchStates": {}
    }
  },
  {
    "id": 15,
    "tier": "express",
    "tierName": "Express",
    "name": "Switchyard Symphony",
    "subtitle": "Cars 3, 2, and 1 approach out of order. Coordinate both switches to reverse the entire consist.",
    "hintNote": "Toggle the northern switch east for Car 1, and set the Auto-Flip switch south so Car 3 takes the long loop while Car 2 cuts straight.",
    "rows": 6,
    "cols": 8,
    "budget": 10,
    "depot": {
      "r": 3,
      "c": 7,
      "entryDir": "W"
    },
    "cars": [
      {
        "id": 3,
        "r": 3,
        "c": 1,
        "dir": "E"
      },
      {
        "id": 2,
        "r": 1,
        "c": 0,
        "dir": "E"
      },
      {
        "id": 1,
        "r": 0,
        "c": 2,
        "dir": "E"
      }
    ],
    "obstacles": [
      {
        "r": 0,
        "c": 0,
        "kind": "pines"
      },
      {
        "r": 2,
        "c": 4,
        "kind": "boulder"
      },
      {
        "r": 4,
        "c": 4,
        "kind": "pond"
      },
      {
        "r": 0,
        "c": 7,
        "kind": "pines"
      }
    ],
    "fixedTracks": [
      {
        "r": 3,
        "c": 2,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "N",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 3,
        "c": 3,
        "type": "switch",
        "stem": "W",
        "branchA": "E",
        "branchB": "S",
        "active": 0,
        "autoFlip": true,
        "toggleable": true
      },
      {
        "r": 3,
        "c": 5,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 3,
        "c": 6,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "N",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 0,
        "c": 3,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 0,
        "c": 4,
        "type": "switch",
        "stem": "W",
        "branchA": "S",
        "branchB": "E",
        "active": 0,
        "autoFlip": false,
        "toggleable": true
      },
      {
        "r": 0,
        "c": 5,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 0,
        "c": 6,
        "type": "track",
        "conns": [
          "W",
          "S"
        ]
      },
      {
        "r": 1,
        "c": 6,
        "type": "track",
        "conns": [
          "N",
          "S"
        ]
      },
      {
        "r": 2,
        "c": 6,
        "type": "track",
        "conns": [
          "N",
          "S"
        ]
      },
      {
        "r": 4,
        "c": 5,
        "type": "track",
        "conns": [
          "E",
          "N"
        ]
      }
    ],
    "solution": {
      "tracks": [
        {
          "r": 1,
          "c": 1,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 1,
          "c": 2,
          "type": "track",
          "conns": [
            "W",
            "S"
          ]
        },
        {
          "r": 2,
          "c": 2,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        },
        {
          "r": 3,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 4,
          "c": 3,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        },
        {
          "r": 5,
          "c": 3,
          "type": "track",
          "conns": [
            "N",
            "E"
          ]
        },
        {
          "r": 5,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 5,
          "c": 5,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 5,
          "c": 6,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        },
        {
          "r": 4,
          "c": 6,
          "type": "track",
          "conns": [
            "S",
            "W"
          ]
        }
      ],
      "switchStates": {
        "3,3": 1,
        "0,4": 1
      }
    }
  },
  {
    "id": 16,
    "tier": "express",
    "tierName": "Express",
    "name": "Fox Valley Grand Line",
    "subtitle": "The flagship Tri-City finale: coordinate a diamond crossing and two brass switches for all three cars.",
    "hintNote": "Toggle the western switch east for Car 1 and the southern switch south so Car 3 bypasses the pond cleanly.",
    "rows": 6,
    "cols": 8,
    "budget": 9,
    "depot": {
      "r": 2,
      "c": 7,
      "entryDir": "W"
    },
    "cars": [
      {
        "id": 1,
        "r": 2,
        "c": 0,
        "dir": "E"
      },
      {
        "id": 2,
        "r": 0,
        "c": 1,
        "dir": "E"
      },
      {
        "id": 3,
        "r": 4,
        "c": 0,
        "dir": "E"
      }
    ],
    "obstacles": [
      {
        "r": 1,
        "c": 1,
        "kind": "boulder"
      },
      {
        "r": 0,
        "c": 6,
        "kind": "pines"
      },
      {
        "r": 4,
        "c": 4,
        "kind": "pond"
      },
      {
        "r": 1,
        "c": 5,
        "kind": "boulder"
      },
      {
        "r": 3,
        "c": 1,
        "kind": "pines"
      }
    ],
    "fixedTracks": [
      {
        "r": 2,
        "c": 1,
        "type": "switch",
        "stem": "W",
        "branchA": "S",
        "branchB": "E",
        "active": 0,
        "autoFlip": false,
        "toggleable": true
      },
      {
        "r": 2,
        "c": 3,
        "type": "cross"
      },
      {
        "r": 2,
        "c": 5,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 2,
        "c": 6,
        "type": "switch",
        "stem": "E",
        "branchA": "W",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": false
      },
      {
        "r": 4,
        "c": 2,
        "type": "switch",
        "stem": "W",
        "branchA": "E",
        "branchB": "S",
        "active": 0,
        "autoFlip": false,
        "toggleable": true
      },
      {
        "r": 0,
        "c": 2,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 0,
        "c": 3,
        "type": "track",
        "conns": [
          "W",
          "S"
        ]
      },
      {
        "r": 4,
        "c": 1,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 5,
        "c": 2,
        "type": "track",
        "conns": [
          "N",
          "E"
        ]
      },
      {
        "r": 5,
        "c": 3,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 5,
        "c": 4,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      },
      {
        "r": 5,
        "c": 5,
        "type": "track",
        "conns": [
          "W",
          "E"
        ]
      }
    ],
    "solution": {
      "tracks": [
        {
          "r": 2,
          "c": 2,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 2,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 1,
          "c": 3,
          "type": "track",
          "conns": [
            "N",
            "S"
          ]
        },
        {
          "r": 3,
          "c": 3,
          "type": "track",
          "conns": [
            "N",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 4,
          "type": "track",
          "conns": [
            "W",
            "E"
          ]
        },
        {
          "r": 3,
          "c": 5,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        },
        {
          "r": 5,
          "c": 6,
          "type": "track",
          "conns": [
            "W",
            "N"
          ]
        },
        {
          "r": 4,
          "c": 6,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        },
        {
          "r": 3,
          "c": 6,
          "type": "track",
          "conns": [
            "S",
            "N"
          ]
        }
      ],
      "switchStates": {
        "2,1": 1,
        "4,2": 1
      }
    }
  }
];

  if (typeof module !== "undefined" && module.exports) {
    module.exports = RAIL_SWITCH_LEVELS;
  }
  if (root) {
    root.RAIL_SWITCH_LEVELS = RAIL_SWITCH_LEVELS;
  }
})(typeof window !== "undefined" ? window : globalThis);
