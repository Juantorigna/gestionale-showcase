The reservation gets to prenotati table intat as with the actual length provided by the client who made it.

Since clients ussually forget to state that they have bike rakcs behid their vehicles, we need to round up the length (not literally in the db but in working memory while assigning it) so they wiull actually fit. Every pitch has a different real length.

Anything from 5m to 5.4 must be rounded to 5.5m
Anything from 5.6m to 5.9 must be rounded to 6m
Anything from 6m to 6.4 must be rounded to 6.5m
Anything from 6.5m to 6.9m must be rounded to 7m
Anything from 7m to 7.4 must be rounded to 7.5m
Anything from 7.5m on can be assigned to any 7.5m+ pitches
Anything over 7.5m must be assigned to a 9m pitch.

Now, if anything with more than 4A of electricity must be assigned with prority to the following pitches based on the related length:

Pitches 1-4
Pitch 13 and 9
Pitches 14-17
Pitch 18 and 26
Pitches 27-20
Pitch 31, 39 and 44

If these are already all full, proceed with anyother pitch. However, try to not put vehicles with more than 4A close to each other since they'd be plugged to the same panel and I dont want to overload it.
If even this layer is not applyiable anymore, then poroceed simply accordignly to the length.

Reservations with the same name must be as close as possible, even one next to the other if achivable. This beacuse they are made by the same person for multiple vehicles.

The following pitches are the closest to the street side: 1, 13, 14, 26, 27, 39, 44. I want the system to start filling starting from the furthest from the street side ones. Reservations with more than one day stay have priority to stay the furthest from the street. Reservations for 3 days have priority over 2 days ones, 4 days over 3 days and so on. (See pic attached in the message to understand how the area is organized).

If all pitches of 5.5m length are assigned, then a 5m-5.4m must be parked into a 6m pitch. Once both 5.5m and 6m ones have all been assigned, then the system must block reservations for 5m-5.4m vehicles by writing into config.json as intended.
This has to be done for all lengths. If an x length can be accomodated into the next step one, then assign it into the next one if the shortest accomodating ones are all full. Block the shortest accomodating length once the shortest accomodating step + the following one are fully assigned.




